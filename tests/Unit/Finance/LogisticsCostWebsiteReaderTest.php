<?php

namespace Tests\Unit\Finance;

use App\Modules\Finance\Application\{LogisticsCostErpReader,LogisticsCostWebsiteReader};
use App\Modules\Orders\Application\Contracts\{WooCommerceOrderGateway,WooCommerceOrderRefundGateway};
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class LogisticsCostWebsiteReaderTest extends TestCase
{
    private function reader(array $refunds=[]):LogisticsCostWebsiteReader
    {
        $gateway=$this->createStub(WooCommerceOrderGateway::class);
        $refund=$this->createStub(WooCommerceOrderRefundGateway::class);
        $refund->method('fetchRefunds')->willReturn(['items'=>$refunds,'total_pages'=>1,'pagination'=>['verified'=>true,'total'=>count($refunds),'pages'=>1]]);
        $erp=(new ReflectionClass(LogisticsCostErpReader::class))->newInstanceWithoutConstructor();
        return new LogisticsCostWebsiteReader($gateway,$refund,$erp);
    }
    private function order(array $extra=[]):array
    {
        return $extra+['id'=>100,'status'=>'completed','currency'=>'USD','total'=>'110.00','total_tax'=>'10.00','refunds'=>[]];
    }
    public function test_tax_and_refund_are_not_double_deducted():void
    {
        $r=$this->reader([['id'=>9,'amount'=>'22.00','total_tax'=>'-2.00']]);
        self::assertSame('80.0000',$r->assess($this->order(['refunds'=>[['id'=>9,'total'=>'-22.00']]]))['net']);
        self::assertNull($r->assess($this->order(['refunds'=>[['id'=>9,'total'=>'-21.00']]]))['net']);
    }
    public function test_zero_tax_refund_and_paid_status_review():void
    {
        $r=$this->reader();
        $a=$r->assess($this->order(['status'=>'on-hold','total_tax'=>'0','refunds'=>[['id'=>9,'total'=>'-20.00']]]));
        self::assertSame('90.0000',$a['net']);self::assertSame('PAID_STATUS_REVIEW',$a['reason']);
        self::assertNull($r->assess($this->order(['refunds'=>null]))['net']);
    }
}
