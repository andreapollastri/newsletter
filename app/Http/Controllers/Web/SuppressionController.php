<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Models\Suppression;
use App\Services\SubscriberPrivacy;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Addresses that must never be added or imported again. The list keeps keyed hashes, not addresses:
 * it can be checked, not read.
 */
class SuppressionController extends Controller
{
    public function index(Request $request, SubscriberPrivacy $privacy): Response
    {
        $this->authorizeManagement($request);

        $check = trim((string) $request->query('check'));

        return Inertia::render('suppression/index', [
            'entries' => Suppression::query()->with('addedBy:id,name')->latest('id')->paginate(50)->withQueryString()
                ->through(fn (Suppression $entry): array => [
                    'id' => $entry->id,
                    'fingerprint' => substr($entry->email_hash, 0, 12),
                    'reason' => $entry->reason,
                    'note' => $entry->note,
                    'added_by' => $entry->addedBy?->name,
                    'created_at' => $entry->created_at?->toIso8601String(),
                ]),
            'check' => $check === '' ? null : [
                'email' => $check,
                'suppressed' => $privacy->isSuppressed($check),
                'can_come_back' => $privacy->canComeBack($check),
                'fingerprint' => substr($privacy->hash($check), 0, 12),
            ],
            'comingBack' => SubscriberPrivacy::reasonsLiftedByConfirming(),
        ]);
    }

    /**
     * Which addresses on the list their owner can bring back by subscribing again and confirming.
     */
    public function policy(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);

        $reasons = array_values(array_intersect(Suppression::REASONS, $request->validate([
            'reasons' => ['present', 'array'],
            'reasons.*' => ['string', Rule::in(Suppression::REASONS)],
        ])['reasons']));

        $before = SubscriberPrivacy::reasonsLiftedByConfirming();

        if ($before !== $reasons) {
            Settings::set(SubscriberPrivacy::COMING_BACK, $reasons);
            Audit::action('settings.updated', null, ['old' => [SubscriberPrivacy::COMING_BACK => $before], 'new' => [SubscriberPrivacy::COMING_BACK => $reasons]]);
        }

        return back()->with('success', __('Settings saved.'));
    }

    public function store(Request $request, SubscriberPrivacy $privacy): RedirectResponse
    {
        $this->authorizeManagement($request);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reason' => ['required', Rule::in([Suppression::MANUAL, Suppression::COMPLAINT])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $entry = $privacy->suppress($data['email'], $data['reason'], $request->user(), $data['note'] ?? null);

        // Someone on the list is not written to any more.
        $subscriber = Subscriber::query()->where('email', $data['email'])->first();
        if ($subscriber !== null && $subscriber->status->value !== 'unsubscribed') {
            SubscriberPrivacy::from($data['reason'], fn () => $subscriber->update(['status' => 'unsubscribed', 'unsubscribed_at' => now()]));
        }

        Audit::action('suppression.added', null, ['fingerprint' => substr($entry->email_hash, 0, 12), 'reason' => $data['reason']]);

        return back()->with('success', __('Address added to the suppression list.'));
    }

    public function destroy(Request $request, Suppression $suppression): RedirectResponse
    {
        $this->authorizeManagement($request);

        $suppression->delete();

        Audit::action('suppression.removed', null, ['fingerprint' => substr($suppression->email_hash, 0, 12), 'reason' => $suppression->reason]);

        return back()->with('success', __('Address removed from the suppression list.'));
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->can('suppression.manage'), 403);
    }
}
