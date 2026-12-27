<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use stdClass;

class RegistrationIpControls
{
    public static function normalize(?string $ip): ?string
    {
        return filter_var($ip, FILTER_VALIDATE_IP) === false ? null : inet_ntop(inet_pton($ip));
    }

    /** @param Closure(): User $create */
    public function register(Request $request, Closure $create, string $verification): User
    {
        $ip = self::normalize($request->ip());

        [$user, $block] = DB::transaction(function () use ($ip, $create): array {
            $state = null;
            if ($ip !== null) {
                $state = $this->lock($ip);
                $this->rejectIfBlocked($ip);
            }

            $user = $create();
            $block = $state === null ? null : $this->record($user->id, $ip, $state);

            return [$user, $block];
        }, attempts: 3);

        Log::notice('Registration accepted', ['user_id' => $user->id, 'ip' => $ip, 'verification' => $verification]);

        if ($block !== null) {
            Log::warning('Registration IP automatically blocked', [
                'user_id' => $user->id,
                'ip' => $ip,
                'offenses' => $block['offenses'],
                'expires_at' => $block['expires_at']?->toIso8601String(),
            ]);
        }

        return $user;
    }

    public function activeBlocks(): Builder
    {
        return DB::table('registration_ip_blocks')
            ->where(fn (Builder $query) => $query->where('permanent', true)->orWhere('expires_at', '>', now()));
    }

    /**
     * Persist a registration-only ban, serialized with registrations and admin releases.
     * Returns true only when a new permanent block is created.
     */
    public function blockPermanently(string $ip): bool
    {
        return DB::transaction(function () use ($ip): bool {
            $state = $this->lock($ip);
            if ($state->permanent) {
                return false;
            }

            DB::table('registration_ip_blocks')->where('ip', $ip)->update([
                'offenses' => (int) $state->offenses + 1,
                'expires_at' => null,
                'permanent' => true,
            ]);

            return true;
        }, attempts: 3);
    }

    public function rejectIfBlocked(string $ip): void
    {
        $block = $this->activeBlocks()->where('ip', $ip)->first();
        abort_if($block?->permanent, 429, 'Registration blocked.');

        $timestamp = $block?->expires_at === null ? 0 : Carbon::parse($block->expires_at)->timestamp;
        $retryAfter = $timestamp - now()->timestamp;

        abort_if($retryAfter > 0, 429, 'Registration temporarily blocked.', ['Retry-After' => (string) $retryAfter]);
    }

    /** Serializes registrations and manual releases for this IP inside a transaction. */
    private function lock(string $ip): stdClass
    {
        DB::table('registration_ip_blocks')->upsert([['ip' => $ip]], ['ip'], ['ip']);

        return DB::table('registration_ip_blocks')->where('ip', $ip)->lockForUpdate()->first();
    }

    /** @return array{offenses: int, expires_at: ?Carbon}|null */
    private function record(int $userId, string $ip, stdClass $state): ?array
    {
        $now = now();
        DB::table('portal_registration_events')->insert([
            'user_id' => $userId,
            'ip' => $ip,
            'created_at' => $now,
        ]);

        $count = DB::table('portal_registration_events')->where('ip', $ip)
            ->where('created_at', '>', $now->copy()->subDay())->limit(2)->get(['user_id'])->count();

        if ($count < 2) {
            return null;
        }

        $offenses = (int) $state->offenses + 1;
        $expiresAt = match ($offenses) {
            1 => $now->copy()->addDay(),
            2 => $now->copy()->addWeek(),
            default => null,
        };

        DB::table('registration_ip_blocks')->where('ip', $ip)->update([
            'offenses' => $offenses,
            'expires_at' => $expiresAt,
            'permanent' => $expiresAt === null,
        ]);

        return ['offenses' => $offenses, 'expires_at' => $expiresAt];
    }

    public function unblock(string $ip, int $adminId): void
    {
        DB::transaction(function () use ($ip): void {
            $this->lock($ip);
            DB::table('registration_ip_blocks')->where('ip', $ip)->update(['expires_at' => null, 'permanent' => false]);
            DB::table('portal_registration_events')->where('ip', $ip)->delete();
        }, attempts: 3);

        // A manual release must also remove any legacy cached cooldown and
        // rejected-attempt counter; the ordinary registration limits still apply.
        Cache::forget('registration-cooldown:'.$ip);
        Cache::forget('registration-cooldown-history:'.$ip);
        RateLimiter::clear('registration-rejected:'.$ip);

        Log::notice('Portal registration IP block removed', ['ip' => $ip, 'admin_id' => $adminId]);
    }

    public function prune(): void
    {
        DB::table('portal_registration_events')->where('created_at', '<=', now()->subDay())->delete();
        DB::table('registration_ip_blocks')->where('offenses', 0)->where('permanent', false)
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '<=', now()))
            ->whereNotIn('ip', DB::table('portal_registration_events')->select('ip'))->delete();
    }
}
