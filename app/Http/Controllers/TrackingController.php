<?php

namespace App\Http\Controllers;

use App\Models\MessageClick;
use App\Models\MessageOpen;
use App\Models\MessageSend;
use App\Support\Tracking;
use App\Support\UserAgentInfo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TrackingController extends Controller
{
    /**
     * The pixel of an email. The first request of a send is its open; later ones add to the total.
     * Requests made by machines — mail privacy proxies, scanners — are kept apart: they say that the
     * message arrived, not that somebody read it.
     */
    public function open(string $messageSend, Request $request): Response
    {
        if (! Str::isUuid($messageSend)) {
            abort(404);
        }

        $record = Tracking::mode() === 'off' ? null : MessageSend::find($messageSend);

        if ($record) {
            $details = $this->details($request);

            $this->recordIfNotBounced($record, function (MessageSend $record) use ($details): void {
                $open = MessageOpen::query()->firstOrCreate(
                    ['message_send_id' => $record->id],
                    ['opened_at' => now(), 'last_opened_at' => now()] + $details,
                );

                if ($open->wasRecentlyCreated) {
                    if (! $details['is_machine']) {
                        $record->increment('opens_count');
                    }

                    return;
                }

                if ($details['is_machine']) {
                    return;
                }

                // A person, after a machine or after themselves: theirs is the open that counts.
                $open->update(($open->is_machine ? ['opened_at' => now(), 'opens_total' => 1] + $details : ['opens_total' => $open->opens_total + 1]) + ['last_opened_at' => now()]);
                $record->increment('opens_count');
            });
        }

        $pixel = hex2bin('47494638396101000100800000000000ffffff21f90401000000002c000000000100010000020144003b');

        return response($pixel)
            ->header('Content-Type', 'image/gif')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    /**
     * A tracked link: records the click and sends the person on. The destination is part of what
     * was signed when the email was written, so the address cannot be used to redirect elsewhere.
     */
    public function click(string $messageSend, Request $request): RedirectResponse
    {
        if (! Str::isUuid($messageSend)) {
            abort(404);
        }

        $url = $request->query('url');

        if (! $url) {
            abort(400, 'Missing URL parameter');
        }

        $decodedUrl = base64_decode($url);

        if (! $decodedUrl || ! filter_var($decodedUrl, FILTER_VALIDATE_URL)) {
            abort(400, 'Invalid URL');
        }

        $record = MessageSend::find($messageSend);

        if (! $this->isTrustedClickLink($request, $record)) {
            abort(403, 'Invalid link signature');
        }

        if ($record && Tracking::mode() !== 'off') {
            $details = $this->details($request);

            $this->recordIfNotBounced($record, function (MessageSend $record) use ($decodedUrl, $details): void {
                $click = MessageClick::query()->firstOrCreate(
                    ['message_send_id' => $record->id, 'url' => $decodedUrl],
                    ['clicked_at' => now(), 'last_clicked_at' => now()] + $details,
                );

                if ($click->wasRecentlyCreated) {
                    if (! $details['is_machine']) {
                        $record->increment('clicks_count');
                    }

                    return;
                }

                if ($details['is_machine']) {
                    return;
                }

                $click->update(($click->is_machine ? ['clicked_at' => now(), 'clicks_total' => 1] + $details : ['clicks_total' => $click->clicks_total + 1]) + ['last_clicked_at' => now()]);
                $record->increment('clicks_count');
            });
        }

        return redirect()->away($decodedUrl);
    }

    /**
     * What is kept about the request. Whether it comes from a machine is worked out here in any
     * case; address, user agent and the program behind it are stored only in the full mode.
     *
     * @return array{ip_address: ?string, user_agent: ?string, client: ?string, device: ?string, os: ?string, is_machine: bool}
     */
    private function details(Request $request): array
    {
        $agent = UserAgentInfo::parse($request->userAgent(), $request->ip());
        $keep = Tracking::keepsRequestDetails();

        return [
            'ip_address' => $keep ? $request->ip() : null,
            'user_agent' => $keep ? mb_substr((string) $request->userAgent(), 0, 255) ?: null : null,
            'client' => $keep ? $agent->client : null,
            'device' => $keep ? $agent->device : null,
            'os' => $keep ? $agent->os : null,
            'is_machine' => $agent->machine,
        ];
    }

    /**
     * New emails carry a signed tracking URL; unsigned links from emails sent before signing was
     * introduced are honoured only when they point at a send that actually exists.
     */
    private function isTrustedClickLink(Request $request, ?MessageSend $record): bool
    {
        if ($request->has('signature')) {
            return $request->hasValidRelativeSignature();
        }

        return $record !== null;
    }

    /**
     * Opens and clicks that arrive after a bounce are ignored. The row lock serialises concurrent
     * requests for the same send, so counters are only incremented once per request.
     */
    private function recordIfNotBounced(MessageSend $record, callable $callback): void
    {
        try {
            DB::transaction(function () use ($record, $callback): void {
                $locked = MessageSend::query()->lockForUpdate()->find($record->id);

                if ($locked === null || $locked->bounce()->exists()) {
                    return;
                }

                $callback($locked);
            });
        } catch (UniqueConstraintViolationException) {
            // Another request recorded the same open or click first.
        }
    }
}
