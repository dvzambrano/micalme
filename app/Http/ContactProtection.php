<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ContactProtection
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function verifies(Request $request): bool
    {
        $secret = config('services.turnstile.secret');
        $token = $request->input('cf-turnstile-response');

        if (! is_string($secret) || $secret === '' || ! is_string($token) || trim($token) === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(5)->post(self::VERIFY_URL, [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $request->ip(),
            ]);
        } catch (Throwable) {
            Log::warning('Contact challenge verification unavailable.');

            return false;
        }

        return $response->successful()
            && $response->json('success') === true
            && $response->json('action') === 'contact'
            && $response->json('hostname') === $request->getHost()
            && Cache::add('contact:challenge:'.hash('sha256', $token), true, now()->addMinutes(5));
    }

    /**
     * Returns a reservation for delivery, or null for a duplicate or quarantined submission.
     *
     * @param  array{name: string, email: string, subject: string, message: string, phone?: string|null}  $contact
     */
    public static function reserve(array $contact): ?string
    {
        $content = $contact['subject']."\n".$contact['message'];
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim($contact['message']))) ?? $contact['message'];
        $fingerprint = hash_hmac('sha256', $normalized, (string) config('app.key'));
        $reservation = 'contact:message:'.$fingerprint;

        if (! Cache::add($reservation, true, now()->addMinutes(15))) {
            return null;
        }

        preg_match_all('~(?:https?://|\bwww\.)[^\s<>]+~iu', $content, $links);
        $financialLure = preg_match('/(?:\$\s*\d[\d.,]{4,}|\b(?:bitcoin|crypto|usdt)\b).{0,60}\b(?:per month|al mes|guaranteed|garantizad[oa]s?)\b/isu', $content);
        if (count(array_unique($links[0])) > 2 || ($links[0] !== [] && $financialLure)) {
            $reference = 'contact:quarantine:'.$fingerprint;
            Cache::put($reference, Crypt::encryptString(json_encode($contact, JSON_THROW_ON_ERROR)), now()->addDays(7));
            Log::notice('Contact message quarantined.', ['reference' => $reference]);

            return null;
        }

        return $reservation;
    }
}
