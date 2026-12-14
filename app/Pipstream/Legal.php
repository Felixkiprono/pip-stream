<?php

namespace App\Pipstream;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Which version of each legal document is current, and which ones a customer has accepted.
 * Versions live in config/pipstream.php ('legal_versions'), next to the dates in web/src/screens/Legal.tsx.
 * Acceptance is always an explicit action (an unticked box the customer ticks), never assumed.
 */
class Legal
{
    /** Documents every customer accepts (Terms, Software Licence, Privacy Policy, Risk Disclosure). The Founding Member terms are informational: founding
     *  membership is never conditional on accepting anything new. */
    public const REQUIRED = ['terms', 'licence', 'privacy', 'risk'];

    public static function versions(): array
    {
        return config('pipstream.legal_versions');
    }

    public static function record(User $u, array $docs, ?string $ip, string $via): void
    {
        $v = self::versions();
        foreach ($docs as $doc) {
            if (! isset($v[$doc])) {
                continue;
            }
            $new = DB::table('legal_acceptances')->insertOrIgnore(['user_id' => $u->id, 'document' => $doc, 'version' => $v[$doc],
                'ip' => $ip, 'via' => $via, 'accepted_at' => now()]);
            if ($new) {
                AuditLog::record($u->id, 'legal_accepted', 'legal_document', $doc, ['version' => $v[$doc], 'via' => $via]);
            }
        }
        $u->forceFill(['terms_version' => $v['terms'], 'terms_accepted_at' => now(), 'terms_accepted_ip' => $ip])->save();
    }

    /** Required documents whose current version this customer hasn't accepted yet. */
    public static function outstanding(User $u): array
    {
        $v = self::versions();
        $have = DB::table('legal_acceptances')->where('user_id', $u->id)->get(['document', 'version'])
            ->map(fn ($a) => $a->document.'@'.$a->version)->all();

        return array_values(array_filter(self::REQUIRED, fn ($d) => ! in_array($d.'@'.$v[$d], $have, true)));
    }
}
