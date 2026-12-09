<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Kern\Companies\Config\ElicitatieConfig;
use Kern\Companies\Models\SeapLiveFetch;
use RuntimeException;

/**
 * Reading e-licitatie for a procurement record, and remembering how that went, so a record is asked about only
 * when it is due (ADR 0032) — the one path for a record being looked at and for the background round alike.
 *
 * - Never read: due.
 * - Found: due again `refreshHours` later while its state can still change; never once final.
 * - Not found: due again after each of `notFoundRetryDays` in turn, then never.
 * - Unavailable (429, 5xx, a timeout): due again after the wait e-licitatie named, or a wait that doubles with each
 *   failure in a row — never, after `maxFailures` in a row; what an earlier read found stays.
 * - Refused (403, a request it calls wrong, an answer not understood): every read stops for `pauseMinutes`.
 *
 * One read of a record at a time: a second asker finds it under way and goes without.
 */
final readonly class LiveDetails
{
    private const PAUSE = 'companies:elicitatie:paused';

    private const MAX_BACKOFF_MINUTES = 24 * 60;

    public function __construct(
        private DirectAcquisitionSource $directAcquisitions,
        private AwardNotificationSource $awardNotifications,
        private AwardNoticeSource $awardNotices,
        private ElicitatieConfig $config,
        private CacheFactory $cache,
    ) {
    }

    /** Whether the record is due a read — never read, or its wait is over — and reads are not paused. */
    public function due(LiveKind $kind, string $number): bool
    {
        if ($this->paused()) {
            return false;
        }

        $fetch = SeapLiveFetch::query()->where('kind', $kind->value)->where('number', $number)->first();

        return $fetch === null || ($fetch->retry_after !== null && $fetch->retry_after->lessThanOrEqualTo(Carbon::now()));
    }

    public function paused(): bool
    {
        return $this->cache->store()->has(self::PAUSE);
    }

    /**
     * Read the record now and record how it went; null when another read of it is under way. Unavailable and
     * refused are recorded, then thrown, so a round can stop; a turn not come in `$waitSeconds` is only thrown.
     *
     * @throws ElicitatieUnavailable|ElicitatieRefused|ElicitatieBusy
     */
    public function read(LiveKind $kind, string $number, int $waitSeconds): ?SeapLiveFetch
    {
        if (LiveKind::ofNumber($number) !== $kind) {
            throw new InvalidArgumentException("{$number} is not a {$kind->value} number.");
        }

        if ($this->paused()) {
            throw new ElicitatieRefused('Reads from e-licitatie are paused after a refusal.');
        }

        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The cache store provides no atomic locks, so a record\'s reads cannot be kept apart.');
        }

        $lock = $store->lock("companies:elicitatie:read:{$kind->value}:{$number}", 300);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->readHeld($kind, $number, $waitSeconds);
        } finally {
            $lock->release();
        }
    }

    private function readHeld(LiveKind $kind, string $number, int $waitSeconds): SeapLiveFetch
    {
        $fetch = SeapLiveFetch::query()->firstOrNew(['kind' => $kind->value, 'number' => $number], ['attempts' => 0, 'failures' => 0]);
        $now = Carbon::now();

        try {
            $read = $this->source($kind)->read($number, $waitSeconds);
        } catch (ElicitatieUnavailable $e) {
            $fetch->failures = $fetch->failures + 1;
            $wait = $e->retryAfterSeconds ?? 60 * min(self::MAX_BACKOFF_MINUTES, 2 ** min($fetch->failures, 11));
            $fetch->fill([
                'status' => $fetch->exists ? $fetch->status : SeapLiveFetch::FAILED,
                'last_http_status' => $e->httpStatus,
                'retry_after' => $fetch->failures >= $this->config->maxFailures
                    ? null
                    : $now->copy()->addSeconds(max(60, min($wait, self::MAX_BACKOFF_MINUTES * 60))),
            ])->save();

            throw $e;
        } catch (ElicitatieRefused $e) {
            $this->cache->store()->put(self::PAUSE, true, $this->config->pauseMinutes * 60);
            $fetch->fill([
                'status' => $fetch->exists ? $fetch->status : SeapLiveFetch::FAILED,
                'last_http_status' => $e->httpStatus,
                'retry_after' => $now->copy()->addMinutes($this->config->pauseMinutes),
            ])->save();
            Log::warning('e-licitatie reads paused.', ['minutes' => $this->config->pauseMinutes, 'reason' => $e->getMessage()]);

            throw $e;
        }

        if ($read === null) {
            $attempts = ($fetch->status === SeapLiveFetch::NOT_FOUND ? $fetch->attempts : 0) + 1;
            $days = $this->config->notFoundRetryDays[$attempts - 1] ?? null;
            $fetch->fill([
                'status' => SeapLiveFetch::NOT_FOUND,
                'attempts' => $attempts,
                'failures' => 0,
                'last_http_status' => 200,
                'fetched_at' => $now,
                'retry_after' => $days === null ? null : $now->copy()->addDays($days),
            ])->save();

            return $fetch;
        }

        $fetch->fill([
            'external_id' => $read->externalId,
            'status' => SeapLiveFetch::FOUND,
            'final' => $read->final,
            'attempts' => 0,
            'failures' => 0,
            'last_http_status' => 200,
            'fetched_at' => $now,
            'retry_after' => $read->final ? null : $now->copy()->addHours($this->config->refreshHours),
        ])->save();

        return $fetch;
    }

    private function source(LiveKind $kind): LiveDetailSource
    {
        return match ($kind) {
            LiveKind::DirectAcquisition => $this->directAcquisitions,
            LiveKind::AwardNotification => $this->awardNotifications,
            LiveKind::AwardNotice => $this->awardNotices,
        };
    }
}
