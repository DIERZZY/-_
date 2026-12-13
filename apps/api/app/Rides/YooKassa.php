<?php

namespace App\Rides;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class YooKassa
{
    public function enabled(): bool
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME);
        $allowedUrl = $scheme === 'https' || ($this->testMode() && app()->environment('local', 'testing') && $scheme === 'http');

        return (bool) config('services.yookassa.enabled') && $allowedUrl
            && ($this->testMode() || app()->isProduction())
            && $this->shopId() !== '' && (string) config('services.yookassa.secret_key') !== ''
            && $this->feeBasisPoints() > 0 && $this->feeBasisPoints() < 10000;
    }

    public function shopId(): string
    {
        return (string) config('services.yookassa.shop_id');
    }

    public function testMode(): bool
    {
        return (bool) config('services.yookassa.test');
    }

    public function feeBasisPoints(): int
    {
        return (int) config('services.yookassa.platform_fee_bps');
    }

    public function matches(object $payment): bool
    {
        return $this->enabled() && $payment->shop_id === $this->shopId() && (bool) $payment->test === $this->testMode();
    }

    public static function responseMatchesMode(array $response, bool $test): bool
    {
        // В примерах API встречаются булевы значения и их строковое представление.
        return in_array($response['test'] ?? null, [$test, $test ? 'true' : 'false'], true);
    }

    /** Доля площадки округляется вверх, цена пассажира остаётся зафиксированной в заявке. */
    public function payoutMinor(int $amount): int
    {
        return $amount - intdiv($amount * $this->feeBasisPoints() + 9999, 10000);
    }

    public function openDeal(object $payment): array
    {
        return $this->send('POST', '/deals', [
            'type' => 'safe_deal',
            'fee_moment' => 'deal_closed',
            'metadata' => ['poputi_payment' => $payment->reference],
        ], 'deal-'.$payment->reference);
    }

    public function createPayment(object $payment): array
    {
        return $this->send('POST', '/payments', [
            'amount' => self::amount((int) $payment->amount_minor),
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $payment->return_url],
            'payment_method_data' => ['type' => 'bank_card'],
            'description' => 'По пути. Бронь №'.$payment->booking_id,
            'metadata' => ['poputi_payment' => $payment->reference],
            'deal' => [
                'id' => $payment->deal_id,
                'settlements' => [['type' => 'payout', 'amount' => self::amount((int) $payment->payout_minor)]],
            ],
        ], 'payment-'.$payment->reference);
    }

    public function payment(string $id): array
    {
        return $this->send('GET', '/payments/'.rawurlencode($id));
    }

    public function createOperation(object $payment, object $operation): array
    {
        if ($operation->kind === 'refund') {
            return $this->send('POST', '/refunds', [
                'payment_id' => $payment->payment_id,
                'amount' => self::amount((int) $payment->amount_minor),
                'description' => 'Возврат брони №'.$payment->booking_id,
            ], 'refund-'.$operation->reference);
        }

        return $this->send('POST', '/payouts', [
            'amount' => self::amount((int) $payment->payout_minor),
            'deal' => ['id' => $payment->deal_id],
            'payout_destination_data' => [
                'type' => 'yoo_money',
                'account_number' => Crypt::decryptString($operation->payout_wallet),
            ],
            'metadata' => ['poputi_operation' => $operation->reference],
            'description' => 'Выплата за поездку по брони №'.$payment->booking_id,
        ], 'payout-'.$operation->reference);
    }

    public function operation(string $kind, string $id): array
    {
        return $this->send('GET', '/'.$kind.'s/'.rawurlencode($id));
    }

    public static function amount(int $minor): array
    {
        return ['value' => sprintf('%d.%02d', intdiv($minor, 100), $minor % 100), 'currency' => 'RUB'];
    }

    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9-]{1,100}\z/', $value) === 1;
    }

    public static function checkoutUrl(mixed $value): ?string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($value);
        $host = strtolower($parts['host'] ?? '');
        $official = in_array($host, ['yookassa.ru', 'yoomoney.ru'], true)
            || str_ends_with($host, '.yookassa.ru') || str_ends_with($host, '.yoomoney.ru');

        return ($parts['scheme'] ?? '') === 'https' && $official
            && ($parts['port'] ?? 443) === 443 && ! isset($parts['user']) && ! isset($parts['pass']) ? $value : null;
    }

    private function send(string $method, string $path, array $data = [], ?string $key = null): array
    {
        $client = Http::withBasicAuth($this->shopId(), (string) config('services.yookassa.secret_key'))
            ->baseUrl('https://api.yookassa.ru/v3')->acceptJson()->asJson()->withoutRedirecting()->connectTimeout(3)->timeout(12);

        try {
            $response = $method === 'GET'
                ? $client->get($path)
                : $client->withHeaders(['Idempotence-Key' => $key])->post($path, $data);
        } catch (ConnectionException) {
            abort(503, 'ЮKassa сейчас недоступна. Повторите проверку статуса позже.');
        }
        $body = $response->json();
        abort_unless($response->successful() && is_array($body), 503, 'ЮKassa пока не подтвердила операцию. Проверьте статус позже.');

        return $body;
    }
}
