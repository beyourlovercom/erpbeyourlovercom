<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use App\Modules\Inventory\Application\WarehouseCost\TianyunDeBillFileReader;
use App\Modules\Inventory\Application\WarehouseCost\WarehouseBillProviderAdapter;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use InvalidArgumentException;

final class TianyunDeWarehouseBillProviderAdapter implements WarehouseBillProviderAdapter
{
    public function __construct(private readonly TianyunDeBillFileReader $reader){}
    public function key():string{return 'tianyun-de';}
    public function parserVersion():string{return TianyunDeBillFileReader::PARSER_VERSION;}
    public function assertWarehouse(Warehouse $warehouse):void
    {
        if(strtoupper((string)$warehouse->code)!=='DE')throw new InvalidArgumentException('德国天运账单仅可归属德国仓。');
    }
    public function read(string $path):array{return $this->reader->read($path);}
}
