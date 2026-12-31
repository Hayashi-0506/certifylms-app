<?php

declare(strict_types=1);

namespace App\Http\Controllers\MeetingQuota;

use App\Exceptions\MeetingQuota\UserNotInProgressException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MeetingQuota\CheckoutRequest;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Services\Stripe\StripeException;
use App\UseCases\MeetingQuota\CreateCheckoutAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * 受講生の追加面談購入(購入画面 → Stripe の決済画面 → 完了画面)。学習中の受講生だけが使える。
 */
class CheckoutController extends Controller
{
    /**
     * 購入画面。公開中の面談パックを並び順で表示する。
     *
     * @throws UserNotInProgressException 学習中でない受講生
     */
    public function select(): View
    {
        // コーチ・管理者はルートの role:student で拒否済みなので、ここで拒否されるのは学習中でない受講生だけ
        if (Gate::denies('purchase-meeting-quota')) {
            throw new UserNotInProgressException;
        }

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
        } catch (StripeException $e) {
            Log::channel('stripe')->error($e->getMessage(), ['user_id' => $request->user()->id]);

            return redirect()->route('meeting-quota.checkout.select')
                ->with('error', '決済画面を開けませんでした。時間をおいてもう一度お試しください。');
        }

        return redirect()->away($result->checkoutUrl, 303);
    }

    /**
     * 決済完了画面(Stripe の決済画面からの戻り先)。表示だけを行い、購入の状態も残数も変えない。
     *
     * 残数の加算は通知(Webhook)の受信時だけに行うので、通知より先に戻ってきたときは「決済待ち」と表示される。
     */
    public function success(Request $request): View
    {
        $sessionId = $request->query('session_id');

        $payment = is_string($sessionId) && $sessionId !== ''
            ? Payment::query()
                ->with('meetingPack')
                ->where('stripe_checkout_session_id', $sessionId)
                ->where('user_id', $request->user()->id)
                ->first()
            : null;

        return view('meeting-quota.success', ['payment' => $payment]);
    }
}
