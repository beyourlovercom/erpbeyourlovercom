<?php

namespace App\Modules\Support\Application\TicketOS;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class TicketReportPeriod
{
    public function __construct(public string $mode,public string $from,public string $to,public string $startUtc,public string $endUtc) {}

    public static function from(array $input):self
    {
        $d=Validator::make($input,[
            'mode'=>['nullable',Rule::in(['week','month','custom'])],
            'from'=>['nullable','date_format:Y-m-d'],
            'to'=>['nullable','date_format:Y-m-d'],
        ])->validate();
        $today=CarbonImmutable::now('Asia/Shanghai')->startOfDay();
        $mode=$d['mode']??'month';
        $anchor=CarbonImmutable::parse($d['from']??$today->toDateString(),'Asia/Shanghai')->startOfDay();
        $start=match($mode){'week'=>$anchor->startOfWeek(1),'month'=>$anchor->startOfMonth(),default=>$anchor};
        $end=match($mode){'week'=>$start->addDays(6),'month'=>$start->endOfMonth()->startOfDay(),default=>CarbonImmutable::parse($d['to']??$anchor->toDateString(),'Asia/Shanghai')->startOfDay()};
        abort_if($start>$today || $end<$start || $start->diffInDays($end)>365,422,'请选择有效期间（最多366天）。');
        // Current week/month is a period-to-date preview, never a future final report.
        $end=$end->min($today);
        return new self($mode,$start->toDateString(),$end->toDateString(),$start->utc()->toDateTimeString(),$end->addDay()->utc()->toDateTimeString());
    }

    public function completeMonth():bool
    {
        $start=CarbonImmutable::parse($this->from,'Asia/Shanghai');
        return $this->mode==='month' && $start->day===1 && $start->endOfMonth()->toDateString()===$this->to
            && $this->to<CarbonImmutable::now('Asia/Shanghai')->toDateString();
    }

    public function metadata():array
    {
        return ['mode'=>$this->mode,'from'=>$this->from,'to'=>$this->to,'timezone'=>'Asia/Shanghai','basis'=>'recorded_at','start_utc'=>$this->startUtc,'end_utc_exclusive'=>$this->endUtc];
    }
}
