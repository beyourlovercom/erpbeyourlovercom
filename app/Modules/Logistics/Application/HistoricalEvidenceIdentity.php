<?php

namespace App\Modules\Logistics\Application;

trait HistoricalEvidenceIdentity
{
    private function exactOrder(array $candidate, mixed $providerOrder): bool
    {
        if (($candidate['identity']['exact'] ?? false) !== true) {
            return false;
        }
        $erpOrderId = trim((string) data_get($candidate, 'order.erp_order_id', ''));
        if (preg_match('/(?|^C(\d+)-007$|-c(\d+)$)/iD', $erpOrderId, $erp) !== 1) {
            return false;
        }
        $providerOrder = strtoupper(trim((string) $providerOrder));
        if (preg_match('/^C(\d+)(?:-007)?$/D', $providerOrder, $source) !== 1) {
            return false;
        }

        return $erp[1] === $source[1];
    }

    /** @param array<string,mixed> $candidate */
    private function candidateTracking(array $candidate): string
    {
        return strtoupper(trim((string) data_get($candidate, 'evidence.tracking_number', '')));
    }

    /** @param array<string,mixed> $candidate */
    private function withSource(array $candidate, string $source): array
    {
        $current = trim((string) ($candidate['evidence_source'] ?? ''));
        $sources = array_values(array_filter(explode('+', $current), static fn (string $value): bool => $value !== ''));
        if (! in_array($source, $sources, true)) {
            $sources[] = $source;
        }
        $candidate['evidence_source'] = implode('+', $sources);

        return $candidate;
    }

    /** @param array<string,mixed> $candidate @return array<string,mixed> */
    private function sourceConflict(array $candidate): array
    {
        $conflicts = is_array($candidate['conflicts'] ?? null) ? $candidate['conflicts'] : [];
        $conflicts['source_evidence_conflict'] = true;
        $candidate['conflicts'] = $conflicts;

        return $candidate;
    }
}
