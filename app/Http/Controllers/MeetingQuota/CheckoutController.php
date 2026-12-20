<?php

declare(strict_types=1);

namespace App\Http\Controllers\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Exceptions\MeetingQuota\MeetingPackNotPurchasableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MeetingQuota\CheckoutRequest;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Services\Stripe\StripeException;
use App\Services\Stripe\StripeGateway;
use App\UseCases\MeetingQuota\CompletePaymentAction;
use App\UseCases\MeetingQuota\CreateCheckoutAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * 受講生の追加面談購入(購入画面 → Stripe の決済画面 → 完了画面)。学習中の受講生だけが使える。
 */
class CheckoutController extends Controller
{
    /**
     * 購入画面。公開中の面談パックを並び順で表示する。
     */
    public function select(): View
    {
        return view('meeting-quota.checkout-select', [
            'plans' => MeetingPack::query()->published()->ordered()->orderBy('id')->get(),
        ]);
    }

    /**
     * 選んだ面談パックの決済画面(Stripe Checkout)へ送り出す。
     */
    public function create(CheckoutRequest $request, CreateCheckoutAction $action): RedirectResponse
    {
        try {
            $result = $action($request->user(), $request->meetingPack());
        } catch (MeetingPackNotPurchasableException $e) {
            return redirect()->route('meeting-quota.checkout.select')->with('error', $e->getMessage());
        } catch (StripeException $e) {
            Log::channel('stripe')->error($e->getMessage(), ['user_id' => $request->user()->id]);

            return redirect()->route('meeting-quota.checkout.select')
                ->with('error', '決済画面を開けませんでした。時間をおいてもう一度お試しください。');
        }

        return redirect()->away($result->checkoutUrl, 303);
    }

    /**
     * 決済完了画面(Stripe の決済画面からの戻り先)。
     *
     * 通知(Webhook)より先に戻ってきても残数がすぐ反映されるよう、Stripe に決済状態を問い合わせ、
     * 支払い済みならここでも完了処理をする(CompletePaymentAction は何度呼ばれても加算は 1 回だけ)。
     * 問い合わせに失敗しても画面は出し、加算は通知の受信に任せる。
     */
    public function success(Request $request, StripeGateway $stripe, CompletePaymentAction $completePayment): View
    {
        $sessionId = $request->query('session_id');

        $payment = is_string($sessionId) && $sessionId !== ''
            ? Payment::query()
                ->where('stripe_checkout_session_id', $sessionId)
                ->where('user_id', $request->user()->id)
                ->first()
            : null;

        if ($payment !== null && $payment->status === PaymentStatus::Pending) {
            try {
                $completePayment($stripe->retrieveCheckoutSession($payment->stripe_checkout_session_id));
                $payment->refresh();
            } catch (StripeException $e) {
                Log::channel('stripe')->warning($e->getMessage(), ['payment_id' => $payment->id]);
            }
        }

        return view('meeting-quota.success', [
            'payment' => $payment?->load('meetingPack'),
        ]);
    }
}
