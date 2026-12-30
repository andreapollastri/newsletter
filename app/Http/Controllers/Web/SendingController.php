<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessMailboxBounces;
use App\Jobs\ProcessPendingEmails;
use App\Mail\ProviderTest;
use App\Models\MailProvider;
use App\Models\MessageSend;
use App\Services\BounceMailboxReader;
use App\Services\MailProviders;
use App\Support\MailDrivers;
use App\Support\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Administration → Mail providers: the providers newsletters leave through, in their order, with their credits,
 * what happens when one fails, and where each one's bounces come back.
 */
class SendingController extends Controller
{
    /** Fields of a bounce mailbox. */
    private const array MAILBOX_FIELDS = ['protocol', 'host', 'port', 'encryption', 'validate_cert', 'username', 'password', 'folder', 'after', 'move_to'];

    public function index(Request $request, MailProviders $providers): Response
    {
        $this->authorizeManagement($request);

        $sent = MessageSend::query()
            ->whereNotNull('mail_provider_id')
            ->where('sent_at', '>=', now()->subDays(30))
            ->selectRaw('mail_provider_id, count(*) as emails')
            ->groupBy('mail_provider_id')
            ->pluck('emails', 'mail_provider_id');

        $environment = MailProviders::environmentMailerName();

        return Inertia::render('settings/sending', [
            'providers' => MailProvider::query()->orderBy('position')->orderBy('id')->get()->map(fn (MailProvider $provider): array => $this->present($provider, (int) ($sent[$provider->id] ?? 0)))->values(),
            'drivers' => MailDrivers::all(),
            'options' => [
                'strategy' => MailProviders::strategy(),
                'pause_after' => MailProviders::pauseAfter(),
                'pause_minutes' => MailProviders::pauseMinutes(),
                'environment_fallback' => Settings::bool('sending.environment_fallback'),
                'system_emails' => MailProviders::carriesSystemEmails(),
            ],
            'environment' => [
                'mailer' => $environment,
                'transport' => $environment === null ? null : config("mail.mailers.{$environment}.transport"),
                'sends' => MailProviders::environmentMailer() !== null,
            ],
            'waiting' => $providers->inUse() && ! $providers->canSendNow() ? MessageSend::query()->whereNull('sent_at')->whereNull('failed_at')->count() : null,
            'availableAgainAt' => $providers->inUse() && ! $providers->canSendNow() ? $providers->availableAgainAt()?->toIso8601String() : null,
        ]);
    }

    /**
     * How the providers are used: their order or a round robin, and what happens when they fail.
     */
    public function options(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);

        $data = $request->validate([
            'strategy' => ['required', Rule::in(MailProviders::STRATEGIES)],
            'pause_after' => ['required', 'integer', 'min:1', 'max:50'],
            'pause_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'environment_fallback' => ['boolean'],
            'system_emails' => ['boolean'],
        ]);

        $after = [
            'sending.strategy' => $data['strategy'],
            'sending.pause_after' => (int) $data['pause_after'],
            'sending.pause_minutes' => (int) $data['pause_minutes'],
            'sending.environment_fallback' => (bool) ($data['environment_fallback'] ?? false),
            'sending.system_emails' => (bool) ($data['system_emails'] ?? false),
        ];
        $before = [
            'sending.strategy' => MailProviders::strategy(),
            'sending.pause_after' => MailProviders::pauseAfter(),
            'sending.pause_minutes' => MailProviders::pauseMinutes(),
            'sending.environment_fallback' => Settings::bool('sending.environment_fallback'),
            'sending.system_emails' => MailProviders::carriesSystemEmails(),
        ];

        Settings::setMany($after);

        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            Audit::action('settings.updated', null, ['old' => Arr::only($before, $changed), 'new' => Arr::only($after, $changed)]);
        }

        $this->wakeWaitingSends();

        return back()->with('success', __('Settings saved.'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);

        $provider = new MailProvider($this->validated($request, null));
        $provider->position = (int) MailProvider::query()->max('position') + 1;
        $provider->save();

        $this->wakeWaitingSends();

        return back()->with('success', $provider->sends
            ? __('Provider added. Send yourself a test email to see that it works.')
            : __('Provider added.'));
    }

    public function update(Request $request, MailProvider $provider): RedirectResponse
    {
        $this->authorizeManagement($request);

        $mailbox = fn (): array => Arr::only($provider->bounce_settings ?? [], ['protocol', 'host', 'port', 'username', 'folder']);
        $before = $mailbox();

        $provider->fill($this->validated($request, $provider));

        // Another mailbox: what was remembered about the old one says nothing about this one.
        if ($mailbox() !== $before) {
            $provider->forceFill(['mailbox_state' => null, 'bounces_checked_at' => null, 'bounces_error' => null]);
        }

        $provider->save();

        $this->wakeWaitingSends();

        return back()->with('success', __('Provider saved.'));
    }

    public function destroy(Request $request, MailProvider $provider): RedirectResponse
    {
        $this->authorizeManagement($request);

        $provider->delete();

        return back()->with('success', __('Provider removed. The emails it sent stay in the reports.'));
    }

    /**
     * The order the providers are tried in.
     */
    public function order(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);

        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['integer', 'distinct', Rule::exists('mail_providers', 'id')],
        ])['ids'];

        DB::transaction(function () use ($ids): void {
            foreach (array_values($ids) as $position => $id) {
                MailProvider::query()->whereKey($id)->update(['position' => $position + 1]);
            }
        });

        Audit::action('sending.reordered', null, ['order' => MailProvider::query()->whereIn('id', $ids)->orderBy('position')->pluck('name')->all()]);

        return back()->with('success', __('Order saved.'));
    }

    /**
     * Account usage includes mail sent outside Newsletter. Never overwrite local reservations.
     */
    public function usage(Request $request, MailProvider $provider): JsonResponse
    {
        $this->authorizeManagement($request);
        abort_unless($provider->driver === 'resend' && $provider->sends, 404);

        $key = $provider->settings['key'] ?? '';
        abort_if(blank($key), 422);
        $usage = Cache::remember('resend:usage:'.hash('sha256', $key), 60, function () use ($key): array {
            try {
                $response = Http::acceptJson()->withToken($key)->withoutRedirecting()->connectTimeout(2)->timeout(5)
                    ->get('https://api.resend.com/usage');
            } catch (ConnectionException) {
                return ['status' => 'unavailable'];
            }

            if (in_array($response->status(), [401, 403], true)) {
                return ['status' => 'denied'];
            }

            $emails = $response->json('emails');
            if (! $response->successful() || ! is_array($emails)) {
                return ['status' => 'unavailable'];
            }

            $validator = Validator::make(Arr::only($emails, ['daily', 'monthly']), [
                'daily' => 'required|array',
                'monthly' => 'required|array',
                '*.used' => 'required|integer|min:0',
                '*.limit' => 'present|nullable|integer|min:0',
                '*.sent' => 'required|integer|min:0',
                '*.received' => 'required|integer|min:0',
                '*.resets_at' => 'required|date',
            ]);

            return $validator->fails() ? ['status' => 'unavailable'] : ['status' => 'ok', 'emails' => $validator->validated()];
        });

        return response()->json($usage)->header('Cache-Control', 'private, no-store');
    }

    /**
     * Sends a test email through this provider alone, to the person asking. Credits are not counted
     * and failures do not pause it: it is a check, not a newsletter.
     */
    public function test(Request $request, MailProvider $provider): RedirectResponse
    {
        $this->authorizeManagement($request);

        try {
            $mailer = Mail::build(['name' => 'provider-test-'.$provider->id] + $provider->mailerConfig());
            $mailer->alwaysFrom((string) config('mail.from.address'), (string) config('mail.from.name'));
            if ($mailer->to($request->user()->email)->send(new ProviderTest($provider)) === null) {
                return back()->with('error', __('Test email failed. Check the sender, provider settings and available credits.'));
            }
        } catch (Throwable $exception) {
            return back()->with('error', __(':provider refused the email: :error', ['provider' => $provider->name, 'error' => Str::limit($exception->getMessage(), 300)]));
        }

        Audit::action('sending.provider-tested', $provider);

        return back()->with('success', __('Test email sent to :email through :provider.', ['email' => $request->user()->email, 'provider' => $provider->name]));
    }

    /**
     * Connects to the bounce mailbox and counts its messages, without reading or changing any.
     */
    public function mailbox(Request $request, MailProvider $provider): RedirectResponse
    {
        $this->authorizeManagement($request);

        abort_unless($provider->bounces === MailProvider::BOUNCES_MAILBOX, 404);

        try {
            $mailbox = BounceMailboxReader::open($provider->bounce_settings ?? []);
            $count = $mailbox->count();
            $mailbox->close();
        } catch (Throwable $exception) {
            return back()->with('error', __('The mailbox could not be read: :error', ['error' => Str::limit($exception->getMessage(), 300)]));
        }

        ProcessMailboxBounces::dispatch($provider->id);

        return back()->with('success', trans_choice('The mailbox answers: it holds one message. Its bounces are being read now.|The mailbox answers: it holds :count messages. Its bounces are being read now.', $count, ['count' => $count]));
    }

    /**
     * Back in use at once, without waiting for the end of its pause.
     */
    public function resume(Request $request, MailProvider $provider, MailProviders $providers): RedirectResponse
    {
        $this->authorizeManagement($request);

        $providers->resume($provider);
        Audit::action('sending.provider-resumed', $provider);
        $this->wakeWaitingSends();

        return back()->with('success', __(':provider is back in use.', ['provider' => $provider->name]));
    }

    /**
     * The credits of the current period start again — after buying more, for instance.
     */
    public function credits(Request $request, MailProvider $provider, MailProviders $providers): RedirectResponse
    {
        $this->authorizeManagement($request);

        $providers->resetCredits($provider);
        Audit::action('sending.credits-reset', $provider, ['credits' => $provider->credits, 'period' => $provider->credits_period]);
        $this->wakeWaitingSends();

        return back()->with('success', __('The count of :provider starts again from zero.', ['provider' => $provider->name]));
    }

    /**
     * A new webhook address: the old one stops working at once.
     */
    public function rotate(Request $request, MailProvider $provider): RedirectResponse
    {
        $this->authorizeManagement($request);

        $provider->rotateWebhook();
        Audit::action('sending.webhook-rotated', $provider);

        return back()->with('success', __('New address made. The old one no longer works: give the new one to the provider.'));
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->can('settings.manage'), 403);
    }

    /**
     * Something changed that may let the waiting emails leave — a provider resumed, more credits, a
     * new provider: they are queued again now, without waiting for the next pass.
     */
    private function wakeWaitingSends(): void
    {
        if (Cache::has(ProcessPendingEmails::WAITING)) {
            ProcessPendingEmails::dispatch(true);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(MailProvider $provider, int $sent): array
    {
        $definition = MailDrivers::definition($provider->driver);
        $secrets = collect($definition['fields'] ?? [])->where('type', 'secret')->pluck('key')->all();
        $settings = $provider->settings ?? [];
        $bounce = $provider->bounce_settings ?? [];
        $webhookKey = MailDrivers::webhookField($provider->driver)['key'] ?? null;
        $webhookIsSecret = (MailDrivers::webhookField($provider->driver)['type'] ?? null) === 'secret';

        return [
            'id' => $provider->id,
            'name' => $provider->name,
            'driver' => $provider->driver,
            'driver_name' => MailDrivers::name($provider->driver),
            'position' => $provider->position,
            'sends' => $provider->sends,
            'settings' => (object) Arr::except($settings, $secrets),
            'saved_secrets' => array_values(array_filter($secrets, fn (string $key): bool => filled($settings[$key] ?? null))),
            'credits' => $provider->credits,
            'credits_period' => $provider->credits_period,
            'credits_used' => $provider->usedInPeriod(),
            'credits_left' => $provider->creditsLeft(),
            'credits_reset_at' => $provider->credits === null ? null : $provider->periodEnd()?->toIso8601String(),
            'paused_until' => $provider->isPaused() ? $provider->paused_until?->toIso8601String() : null,
            'available' => $provider->isAvailable(),
            'consecutive_failures' => $provider->consecutive_failures,
            'last_error' => $provider->last_error,
            'last_error_at' => $provider->last_error_at?->toIso8601String(),
            'last_sent_at' => $provider->last_sent_at?->toIso8601String(),
            'sent_30_days' => $sent,
            'bounces' => $provider->bounces,
            'bounce' => (object) [
                ...Arr::except($bounce, array_filter(['password', 'validate_cert', $webhookIsSecret ? $webhookKey : null])),
                'validate_cert' => ($bounce['validate_cert'] ?? true) ? 'yes' : 'no',
            ],
            'mailbox_password_saved' => filled($bounce['password'] ?? null),
            'webhook_secret_saved' => $webhookKey !== null && filled($bounce[$webhookKey] ?? null),
            'webhook_url' => $provider->webhookUrl(),
            'bounces_checked_at' => $provider->bounces_checked_at?->toIso8601String(),
            'bounces_error' => $provider->bounces_error,
        ];
    }

    /**
     * The provider as the form sends it, checked against the fields of its driver. An empty secret
     * means "keep the one already saved".
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?MailProvider $provider): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'driver' => [$provider === null ? 'required' : 'sometimes', Rule::in(MailDrivers::ids())],
            'sends' => ['boolean'],
            'credits' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'credits_period' => ['required', Rule::in(MailProvider::PERIODS)],
            'bounces' => ['required', Rule::in(MailProvider::BOUNCE_MODES)],
            'settings' => ['nullable', 'array'],
            'bounce' => ['nullable', 'array'],
        ]);

        $driver = $provider->driver ?? $data['driver'];
        $definition = MailDrivers::definition($driver);
        $saved = $provider?->settings ?? [];
        $savedBounce = $provider?->bounce_settings ?? [];

        $settings = $this->fields($definition['fields'], (array) ($data['settings'] ?? []), $saved, 'settings');

        if ($data['bounces'] === MailProvider::BOUNCES_WEBHOOK && ! MailDrivers::hasWebhook($driver)) {
            throw ValidationException::withMessages(['bounces' => __(':provider does not report bounces with a webhook: read them from a mailbox.', ['provider' => MailDrivers::name($driver)])]);
        }

        $bounceInput = (array) ($data['bounce'] ?? []);
        $bounce = Arr::only($savedBounce, [...self::MAILBOX_FIELDS, ...array_filter([MailDrivers::webhookField($driver)['key'] ?? null])]);

        if ($data['bounces'] === MailProvider::BOUNCES_WEBHOOK && ($field = MailDrivers::webhookField($driver)) !== null) {
            $bounce = array_merge($bounce, $this->fields([$field], $bounceInput, $savedBounce, 'bounce'));
        }

        if ($data['bounces'] === MailProvider::BOUNCES_MAILBOX) {
            $bounce = array_merge($bounce, $this->mailboxSettings($bounceInput, $savedBounce));
        }

        return [
            'name' => trim($data['name']),
            'driver' => $driver,
            'sends' => (bool) ($data['sends'] ?? true),
            'settings' => $settings,
            'credits' => $data['credits'] ?? null,
            'credits_period' => $data['credits_period'],
            'bounces' => $data['bounces'],
            'bounce_settings' => $bounce === [] ? null : $bounce,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function fields(array $fields, array $input, array $saved, string $prefix): array
    {
        $rules = [];
        $values = [];

        foreach ($fields as $field) {
            $key = $field['key'];
            $required = ($field['required'] ?? false) && ! ($field['type'] === 'secret' && filled($saved[$key] ?? null));

            $rules[$key] = [
                $required ? 'required' : 'nullable',
                ...match ($field['type']) {
                    'number' => ['integer', 'min:1', 'max:65535'],
                    'select' => [Rule::in(array_column($field['options'], 'value'))],
                    default => ['string', 'max:2000'],
                },
            ];
        }

        $valid = $this->check($input, $rules, collect($fields)->mapWithKeys(fn (array $field): array => [$field['key'] => Str::lower($field['label'])])->all(), $prefix);

        foreach ($fields as $field) {
            $key = $field['key'];
            $value = $valid[$key] ?? null;

            $values[$key] = match (true) {
                $field['type'] === 'secret' && blank($value) => $saved[$key] ?? null,
                $field['type'] === 'number' && filled($value) => (int) $value,
                is_string($value) => trim($value) === '' ? null : trim($value),
                default => $value,
            };
        }

        return array_filter($values, fn (mixed $value): bool => $value !== null);
    }

    /**
     * Validates one group of the form; the errors carry the name of the group (`settings.host`),
     * as the form knows its fields.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    private function check(array $input, array $rules, array $attributes, string $prefix): array
    {
        $validator = validator($input, $rules, [], $attributes);

        if ($validator->fails()) {
            throw ValidationException::withMessages(collect($validator->errors()->messages())->mapWithKeys(fn (array $messages, string $key): array => ["{$prefix}.{$key}" => $messages])->all());
        }

        return $validator->validated();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function mailboxSettings(array $input, array $saved): array
    {
        $valid = $this->check($input, [
            'protocol' => ['required', Rule::in(['imap', 'pop3'])],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['required', Rule::in(['ssl', 'starttls', 'none'])],
            'validate_cert' => ['nullable', Rule::in(['yes', 'no'])],
            'username' => ['required', 'string', 'max:255'],
            'password' => [filled($saved['password'] ?? null) ? 'nullable' : 'required', 'string', 'max:2000'],
            'folder' => ['nullable', 'string', 'max:255'],
            'after' => ['required', Rule::in(($input['protocol'] ?? 'imap') === 'pop3' ? ['delete', 'keep'] : ['seen', 'delete', 'move', 'keep'])],
            'move_to' => ['nullable', 'required_if:after,move', 'string', 'max:255'],
        ], [
            'host' => __('server'),
            'port' => __('port'),
            'username' => __('username'),
            'password' => __('password'),
            'move_to' => __('folder'),
        ], 'bounce');

        return [
            'protocol' => $valid['protocol'],
            'host' => trim($valid['host']),
            'port' => (int) $valid['port'],
            'encryption' => $valid['encryption'],
            'validate_cert' => ($valid['validate_cert'] ?? 'yes') !== 'no',
            'username' => trim($valid['username']),
            'password' => filled($valid['password'] ?? null) ? $valid['password'] : ($saved['password'] ?? null),
            'folder' => $valid['protocol'] === 'imap' ? (trim((string) ($valid['folder'] ?? '')) ?: 'INBOX') : null,
            'after' => $valid['after'],
            'move_to' => $valid['after'] === 'move' ? trim((string) $valid['move_to']) : null,
        ];
    }
}
