<?php

namespace App\Http\Controllers;

use App\Models\Automation;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Services\SubscriberEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The incoming webhook of an automation: the address another system posts to, to say that the
 * automation's event happened to somebody.
 *
 * The secret is the address itself, so no header is needed — which is what systems that can only
 * "call a URL" ask for. The body is JSON or a form; the email is read from where the automation
 * says. The answer is the same whether the address belongs to a subscriber or not: the endpoint
 * cannot be used to find out who is on the list.
 */
class AutomationWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, SubscriberEvents $events): JsonResponse
    {
        $automation = Automation::query()->where('webhook_token', $token)->where('trigger', 'event')->whereNotNull('trigger_event')->first();

        abort_if($automation === null, 404);

        $payload = $request->isJson() ? $request->json()->all() : $request->post();
        $email = data_get($payload, $automation->emailPath());

        if (! is_string($email) || filter_var($email = strtolower(trim($email)), FILTER_VALIDATE_EMAIL) === false) {
            return response()->json(['received' => false, 'error' => __('No email address was found at ":path" in what was sent.', ['path' => $automation->emailPath()])], 422);
        }

        if (($subscriber = Subscriber::query()->where('email', $email)->first()) !== null) {
            // Data that is too large, or not an object, is left out; the event still counts.
            $events->record($subscriber, $automation->trigger_event, SubscriberEvents::fits($payload) ? $payload : [], SubscriberEvent::WEBHOOK);
        }

        return response()->json(['received' => true], 202);
    }
}
