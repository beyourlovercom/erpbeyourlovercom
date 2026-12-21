<?php
namespace App\Modules\Support\Application\TicketOS;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Excel-readable CSV, no formulas or literal long identifiers interpreted as numbers. */
final class TicketCsv
{
    public static function download(string $filename,array $header,array $rows): StreamedResponse
    {
        return response()->streamDownload(static function() use($header,$rows):void{
            $stream=fopen('php://output','wb');
            fwrite($stream,"\xEF\xBB\xBF");
            fputcsv($stream,$header,',','"','');
            foreach($rows as $row) fputcsv($stream,array_map([self::class,'cell'],$row),',','"','');
            fclose($stream);
        },$filename,['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    /** Selected global report range uses the existing ISO week and UTC+8 boundary. */
    public static function periodBounds(Request $request): ?array
    {
        if (!$request->hasAny(['period','week','month'])) return null;
        $input=$request->validate(['period'=>['required','in:week,month'],'month'=>['sometimes','required','date_format:Y-m'],
            'week'=>['sometimes','required','regex:/^[0-9]{4}-W(?:0[1-9]|[1-4][0-9]|5[0-3])$/D']]);
        if ($input['period']==='month') {
            $value=$input['month']??TicketOperationsReport::currentMonth();
            if(isset($input['week'])||$value<'2000-01'||$value>TicketOperationsReport::currentMonth()) throw ValidationException::withMessages(['month'=>'请选择有效历史月或当前月。']);
            $start=CarbonImmutable::createFromFormat('!Y-m',$value,TicketOperationsReport::TIMEZONE);
            $end=$start->addMonth();
        } else {
            $value=$input['week']??TicketOperationsReport::currentWeek();
            $start=TicketOperationsReport::weekStart($value);
            if(isset($input['month'])||$value<'2000-W01'||$value>TicketOperationsReport::currentWeek()||$start->format('o-\WW')!==$value) throw ValidationException::withMessages(['week'=>'请选择有效历史周或当前周。']);
            $end=$start->addWeek();
        }
        return [$start->utc()->toDateTimeString(),$end->min(CarbonImmutable::now(TicketOperationsReport::TIMEZONE))->utc()->toDateTimeString(),$value];
    }
    private static function cell(mixed $value): string|int
    {
        if(is_int($value)) return $value;
        $value=(string)$value;
        return preg_match('/^(?:[\x00-\x20]*[=+\-@]|\t|\r|\n)|^(?:0\d+|\d{16,})$/u',$value)?"'".$value:$value;
    }
}
