<?php

namespace App\Http\Controllers;

use App\Rides\BookingPayments;
use App\Rides\BookingView;
use App\Rides\YooKassa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

final class BookingPaymentController
{
    public function __construct(private BookingPayments $payments, private BookingView $view, private YooKassa $gateway) {}

    public function create(Request $request, int $booking): JsonResponse
    {
        $user = $request->user()->id;
        $this->payments->start($booking, $user);

        return response()->json(['data' => $this->view->one($booking, $user)]);
    }

    public function refresh(Request $request, int $booking): JsonResponse
    {
        $user = $request->user()->id;
        $this->payments->refresh($booking, $user);

        return response()->json(['data' => $this->view->one($booking, $user)]);
    }

    public function retryPayout(Request $request, int $booking): JsonResponse
    {
        $user = $request->user()->id;
        $this->payments->retryPayout($booking, $user);

        return response()->json(['data' => $this->view->one($booking, $user)]);
    }

    public function payoutDetails(Request $request): JsonResponse
    {
        $wallet = $request->user()->payout_wallet;

        return response()->json(['data' => [
            'wallet_last_four' => $wallet ? substr(Crypt::decryptString($wallet), -4) : null,
            'enabled' => $this->gateway->enabled(),
            'test' => $this->gateway->testMode(),
            'platform_fee_bps' => $this->gateway->enabled() ? $this->gateway->feeBasisPoints() : null,
        ]]);
    }

    public function changePayoutDetails(Request $request): JsonResponse
    {
        $data = $request->validate([
            'wallet' => ['present', 'nullable', 'string', 'regex:/\A[0-9]{11,20}\z/'],
            'password' => ['required', 'current_password'],
        ], ['wallet.regex' => 'Укажите номер кошелька ЮMoney цифрами.']);
        $request->user()->forceFill([
            'payout_wallet' => $data['wallet'] === null ? null : Crypt::encryptString($data['wallet']),
        ])->save();

        return $this->payoutDetails($request);
    }

    public function webhook(Request $request): Response
    {
        $event = $request->input('event');
        $object = $request->input('object');
        if ($request->input('type') === 'notification' && is_string($event) && is_array($object)) {
            $this->payments->notification($event, $object);
        }

        return response('', 200);
    }
}
