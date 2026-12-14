<?php

namespace App\Pipstream;

use Illuminate\Support\Facades\DB;

/**
 * Checks the audit log's hash chain: each row's hash must equal sha256(previous hash + row),
 * recomputed by the same database function that wrote it, and each prev_hash must equal the
 * hash of the row before it. Any UPDATE or DELETE that got past the trigger (for example by a
 * database owner disabling it) shows up as the first broken seq.
 */
class AuditChain
{
    /** @return array{ok: bool, rows: int, first_seq: ?int, last_seq: ?int, broken_at: ?int, problem: ?string} */
    public static function verify(int $chunk = 5000): array
    {
        $rows = 0;
        $first = null;
        $prevHash = null;
        $prevSeq = null;
        $after = 0;
        while (true) {
            $batch = DB::select('select seq, hash, prev_hash, audit_log_digest(prev_hash, a) as recomputed from audit_log a where seq > ? order by seq limit ?', [$after, $chunk]);
            if (! $batch) {
                break;
            }
            foreach ($batch as $r) {
                $first ??= (int) $r->seq;
                if ($r->hash !== $r->recomputed) {
                    return self::out(false, $rows, $first, $prevSeq, (int) $r->seq, 'row was changed after it was written');
                }
                if ($prevSeq !== null && ((int) $r->seq !== $prevSeq + 1 || $r->prev_hash !== $prevHash)) {
                    return self::out(false, $rows, $first, $prevSeq, (int) $r->seq, 'a row before this one is missing or was changed');
                }
                $prevHash = $r->hash;
                $prevSeq = (int) $r->seq;
                $rows++;
            }
            $after = $prevSeq;
        }

        return self::out(true, $rows, $first, $prevSeq, null, null);
    }

    private static function out(bool $ok, int $rows, ?int $first, ?int $last, ?int $broken, ?string $problem): array
    {
        return ['ok' => $ok, 'rows' => $rows, 'first_seq' => $first, 'last_seq' => $last, 'broken_at' => $broken, 'problem' => $problem];
    }
}
