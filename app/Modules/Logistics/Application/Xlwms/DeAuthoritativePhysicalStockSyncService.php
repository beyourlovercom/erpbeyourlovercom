<?php

namespace App\Modules\Logistics\Application\Xlwms;

/** Compatibility entry point for the established DE authoritative workflow. */
final class DeAuthoritativePhysicalStockSyncService
{
    public function __construct(private readonly XlwmsAuthoritativePhysicalStockSyncService $physical) {}

    public function run(bool $apply = false): array
    {
        return $this->physical->run('DE', $apply);
    }

    public function reconcileSnapshot(int $snapshotId, bool $apply = false): array
    {
        return $this->physical->reconcileSnapshot('DE', $snapshotId, $apply);
    }
}
