<?php

namespace App\Services;

use App\IdempotencyKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Exception;

class IdempotencyService
{
    protected $waitTimeout = 6; // seconds
    protected $pollInterval = 100000; // microseconds (0.1s)

    /**
     * Handle an idempotent request.
     *
     * @param string|null $key
     * @param int|null $userId
     * @param string $endpoint
     * @param string $payloadHash
     * @param callable $handler
     * @return mixed
     * @throws Exception
     */
    public function handle(?string $key, ?int $userId, string $endpoint, string $payloadHash, callable $handler)
    {
        // If no key provided, just execute handler (backwards compatibility)
        if (empty($key)) {
            return $handler();
        }

        // Try to insert the idempotency row (first writer wins)
        try {
            $record = IdempotencyKey::create([
                'key' => $key,
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'payload_hash' => $payloadHash,
                'status' => 'processing',
            ]);
        } catch (QueryException $ex) {
            // Unique violation or other error: attempt to load existing record
            $record = IdempotencyKey::where('key', $key)
                ->where('user_id', $userId)
                ->where('endpoint', $endpoint)
                ->first();

            if (!$record) {
                // Unexpected: rethrow
                throw $ex;
            }

            // If completed -> verify payload hash and return stored response
            if ($record->status === 'completed') {
                if ($record->payload_hash === $payloadHash) {
                    return $record->response_body;
                }
                throw new Exception('Idempotency key conflict: different payload', 409);
            }

            // If processing -> poll until completion or timeout
            $waited = 0;
            while ($waited < ($this->waitTimeout * 1000000)) {
                usleep($this->pollInterval);
                $record->refresh();
                if ($record->status === 'completed') {
                    if ($record->payload_hash === $payloadHash) {
                        return $record->response_body;
                    }
                    throw new Exception('Idempotency key conflict: different payload', 409);
                }
                if ($record->status === 'failed') {
                    throw new Exception('Idempotency processing failed previously', 500);
                }
                $waited += $this->pollInterval;
            }

            throw new Exception('Idempotency key is currently being processed; please retry shortly', 409);
        }

        // We are the processor for this key
        try {
            $result = DB::transaction(function () use ($handler) {
                return $handler();
            });

            // Persist result and mark completed
            try {
                $record->response_body = $result;
                $record->status = 'completed';
                $record->save();
            } catch (Exception $e) {
                // best-effort: if saving fails, still return result but log if desired
            }

            return $result;
        } catch (Exception $e) {
            // mark failed
            try {
                $record->status = 'failed';
                $record->save();
            } catch (Exception $_) {
                // ignore
            }
            throw $e;
        }
    }
}
