<?php
namespace App\Modules\Products\Application;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductProviderSnapshot;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
final class ProductReviewImportTemplate {
    public const BASE=['index','title','body','rating','review_date','reviewer_name','reviewer_email','product_url','picture_urls','product_id','product_handle'];
    public const V23_HEADER=[...self::BASE,'source_reference','republish_consent'];
    public const HEADER=[...self::V23_HEADER,'source_system','source_account','review_timezone'];
    public const LEGACY=['product_id','source_reference','reviewer_name','reviewer_email','original_content','rating','reviewed_at','republish_consent'];
    private function connection():string {return (string)config('services.woocommerce.connection_key','beyourlover.com');}
    private function slug(string $s):string {return strtolower(rawurldecode(trim($s)));}
    private function byId(string $id): ?ProductExternalReference {
        if(!preg_match('/^[1-9][0-9]*(?:\.0+)?$/D',$id))return null;
        $id=explode('.',$id)[0];
        $refs=ProductExternalReference::query()->where(['provider'=>'woocommerce','connection_key'=>$this->connection(),'reference_type'=>'product','reference'=>$id])->get();
        return $refs->count()===1?$refs->first():null;
    }
    private function byHandle(string $handle):?ProductExternalReference {
        $handle=$this->slug($handle);
        if($handle===''||str_contains($handle,'/')||str_contains($handle,'?')||str_contains($handle,'#'))return null;
        $refs=[];
        foreach(ProductProviderSnapshot::query()->where(['provider'=>'woocommerce','connection_key'=>$this->connection()])->whereNotNull('permalink')->get(['product_id','remote_product_id','permalink']) as $p){
            $path=parse_url((string)$p->permalink,PHP_URL_PATH);
            if(!is_string($path)||$this->slug(basename(rtrim($path,'/')))!==$handle)continue;
            $r=$this->byId((string)$p->remote_product_id);
            if($r && (int)$r->product_id===(int)$p->product_id)$refs[$r->id]=$r;
        }
        return count($refs)===1?array_values($refs)[0]:null;
    }
    public function normalize(array $row,int $line,bool $legacy=false):array {
        $fail=fn($message)=>ValidationException::withMessages(['csv'=>'第 '.$line.' 行：'.$message]);
        $r=$row;
        if(!$legacy){
            $id=trim((string)($row['product_id']??''));$handle=trim((string)($row['product_handle']??''));
            if($id==='' && $handle==='')throw $fail('必须填写官网 product_id 或 product_handle');
            $a=$id!==''?$this->byId($id):null;$b=$handle!==''?$this->byHandle($handle):null;
            if(($id!==''&&!$a)||($handle!==''&&!$b)||($a&&$b&&(int)$a->id!==(int)$b->id))throw $fail('商品身份不存在、非唯一或 ID 与 handle 冲突；不猜测匹配');
            $ref=$a??$b;
            $urls=[];foreach(preg_split('/[;\r\n]+/',trim((string)($row['picture_urls']??'')),-1,PREG_SPLIT_NO_EMPTY) as $raw){
                $u=trim($raw);$parts=parse_url($u);
                if(strlen($u)>2000||!filter_var($u,FILTER_VALIDATE_URL)||($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass']))throw $fail('图片链接需使用有效 HTTPS URL，不读取外部内容');
                $urls[]=$u;
            }
            $urls=array_values(array_unique($urls));
            if(count($urls)>20)throw $fail('每条最多20张图片');
            $url=trim((string)($row['product_url']??''));
            if($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL)||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)))throw $fail('来源产品链接无效');
            $refText=trim((string)($row['source_reference']??''));
            if($refText==='')$refText='legacy-csv:'.hash('sha256',json_encode([$ref->reference,$row['title']??'',$row['body']??'',$row['rating']??'',$row['review_date']??'',$row['reviewer_name']??'',$row['reviewer_email']??'',$urls],JSON_THROW_ON_ERROR));
            $r=['product_id'=>(int)$ref->product_id,'source_reference'=>$refText,'source_system'=>trim((string)($row['source_system']??'manual'))?:'manual','source_account'=>trim((string)($row['source_account']??'legacy'))?:'legacy','review_timezone'=>trim((string)($row['review_timezone']??'UTC'))?:'UTC','reviewer_name'=>$row['reviewer_name']??null,'reviewer_email'=>$row['reviewer_email']??null,'original_title'=>$row['title']??null,'original_content'=>$row['body']??'','rating'=>$row['rating']??null,'reviewed_at'=>$row['review_date']??null,'source_product_url'=>$url?:null,'source_picture_urls'=>$urls,'republish_consent'=>in_array(strtolower(trim((string)($row['republish_consent']??''))),['1','true','yes'],true)&&!str_starts_with($refText,'legacy-csv:')];
        }
        if($legacy)$r['republish_consent']=in_array(strtolower(trim((string)($r['republish_consent']??''))),['1','true','yes'],true);
        $r['reviewer_email']=trim((string)($r['reviewer_email']??''))?:null;
        $v=Validator::make($r,['product_id'=>['required','integer','exists:products,id'],'source_reference'=>['required','string','max:500'],'source_system'=>['sometimes','required','regex:/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}$/D'],'source_account'=>['sometimes','required','string','max:150'],'review_timezone'=>['sometimes','required','timezone'],'reviewer_name'=>['nullable','string','max:150'],'reviewer_email'=>['nullable','email','max:254'],'original_title'=>['nullable','string','max:500'],'original_content'=>['required','string','max:30000'],'rating'=>['required','integer','between:1,5'],'reviewed_at'=>['required','date','before_or_equal:now'],'republish_consent'=>['required','boolean'],'source_product_url'=>['nullable','string','max:2000'],'source_picture_urls'=>['nullable','array','max:20']]);
        if($v->fails())throw $fail('资料无效：'.implode('、',array_keys($v->errors()->toArray())));
        return $v->validated();
    }
}
