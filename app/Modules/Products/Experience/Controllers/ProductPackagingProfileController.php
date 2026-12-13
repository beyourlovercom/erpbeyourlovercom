<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Products\Application\PackagingPresetCatalog;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductPackagingProfile;
use App\Modules\Products\Infrastructure\Models\ProductPackagingProfileMedia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ProductPackagingProfileController
{
    public function __construct(private readonly AuditRecorder $audit, private readonly PackagingPresetCatalog $presets, private readonly \App\Modules\Products\Application\ProductPackagingPresentation $presentation) {}

    public function edit(int $product): Response
    {
        $item = Product::query()->findOrFail($product);
        $profile = ProductPackagingProfile::query()->with('media')->where('product_id', $item->id)->first();
        return Inertia::render('Products/Packaging', [
            'product'=>['id'=>$item->id,'sku'=>$item->sku,'name'=>$item->name,'barcode_69'=>$item->barcode_69],
            'packagingProfile'=>$profile ? $this->presentation->serialize($profile) : null,
            'presets'=>$this->presentation->presets(),
        ]);
    }

    public function update(Request $request, int $product): RedirectResponse
    {
        $item = Product::query()->findOrFail($product);
        $data = $request->validate([
            'preset_key'=>['nullable','string',Rule::in($this->presets->keys())],
            'method'=>['nullable','string','max:128'],
            'scenario'=>['nullable','string','max:512'],
            'version'=>['nullable','string','max:64'],
            'units_per_carton'=>['sometimes','nullable','integer','min:1','max:100000'],
            'shared_revision'=>['sometimes','required','string','size:64'],
        ]);
        $presetKey = $data['preset_key'] ?? null;
        $customMethod = $presetKey ? null : trim((string)($data['method'] ?? ''));
        if (! $presetKey && $customMethod === '') throw ValidationException::withMessages(['method'=>'定制包装方案需要填写方案名称']);

        DB::transaction(function()use($item,$data,$presetKey,$customMethod,$request){
            $item=Product::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $shared=app(\App\Modules\Products\Application\SharedProductParameters::class);
            if(array_key_exists('units_per_carton',$data)){
                $row=$shared->forProductIds([$item->id])[$item->id]??null;
                abort_unless($row,404);
                $qty=$data['units_per_carton']===null?null:(int)$data['units_per_carton'];
                if($qty!==$row['values']['units_per_carton']){
                    if(!isset($data['shared_revision']))throw ValidationException::withMessages(['shared_revision'=>'箱数已统一到产品参数表，请重新加载后修改。']);
                    $shared->saveOperatorPatch($item->id,$data['shared_revision'],['units_per_carton'=>$qty],$request->user());
                }
            }
            $profile = ProductPackagingProfile::query()->updateOrCreate(
                ['product_id'=>$item->id],
                ['preset_key'=>$presetKey,'custom_method'=>$customMethod,'scenario'=>$data['scenario'] ?? null,'version'=>$data['version'] ?? null,'is_active'=>true],
            );
            $this->audit->record(AuditActor::user($request->user(), AuditSource::Web), 'product.packaging_profile.updated', $profile::class, $profile->id, after:['product_id'=>$item->id,'preset_key'=>$presetKey,'custom_method'=>$customMethod], reason:'product_packaging_profile_updated');
        });
        return back()->with('success', '产品包装引用已保存');
    }

    public function updateBarcode69(Request $request, int $product): RedirectResponse
    {
        $data = $request->validate([
            'barcode_69' => ['present','nullable', 'string', 'regex:/^[0-9]{8,14}$/'],
            'shared_revision'=>['required','string','size:64'],
        ]);
        app(\App\Modules\Products\Application\SharedProductParameters::class)->saveOperatorPatch($product,$data['shared_revision'],['barcode_69'=>$data['barcode_69']],$request->user());
        return back()->with('success', '69条形码已保存');
    }

    public function upload(Request $request, int $product): RedirectResponse
    {
        $item = Product::query()->findOrFail($product);
        $profile = ProductPackagingProfile::query()->where('product_id', $item->id)->first();
        if (! $profile) throw ValidationException::withMessages(['files'=>'请先保存包装方式，再上传产品专属图片']);
        $data = $request->validate([
            'kind'=>['required',Rule::in(['default','rendered','example'])],
            'files'=>['required','array','min:1','max:12'],
            'files.*'=>['required','file','image','mimes:jpeg,jpg,png,webp','max:10240'],
        ]);
        $files = $request->file('files', []);
        if (in_array($data['kind'], ['default','rendered'], true)) $files = array_slice($files, 0, 1);
        $stored=[]; $old=collect();
        try {
            DB::transaction(function () use ($profile,$data,$files,&$stored,&$old): void {
                if (in_array($data['kind'], ['default','rendered'], true)) {
                    $old=$profile->media()->where('kind',$data['kind'])->get();
                    $profile->media()->where('kind',$data['kind'])->delete();
                }
                foreach ($files as $file) {
                    $path=$file->store('products/'.$profile->product_id.'/packaging-profile/'.$profile->id.'/'.$data['kind'],'local');
                    $stored[]=$path;
                    $profile->media()->create(['kind'=>$data['kind'],'disk'=>'local','path'=>$path,'original_name'=>$file->getClientOriginalName(),'mime_type'=>$file->getMimeType(),'size_bytes'=>$file->getSize(),'sort_order'=>$profile->media()->where('kind',$data['kind'])->count()]);
                }
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) Storage::disk('local')->delete($path);
            throw $e;
        }
        foreach ($old as $media) Storage::disk($media->disk)->delete($media->path);
        $this->audit->record(AuditActor::user($request->user(), AuditSource::Web), 'product.packaging_profile.media_uploaded', $profile::class, $profile->id, after:['kind'=>$data['kind'],'count'=>count($files)], reason:'product_packaging_profile_media_uploaded');
        return back()->with('success','包装图片已上传');
    }

    public function destroyMedia(Request $request, ProductPackagingProfileMedia $media): RedirectResponse
    {
        $profile=$media->profile()->firstOrFail();
        $kind=$media->kind;
        Storage::disk($media->disk)->delete($media->path);
        $media->delete();
        $this->audit->record(AuditActor::user($request->user(), AuditSource::Web), 'product.packaging_profile.media_deleted', $profile::class, $profile->id, after:['kind'=>$kind], reason:'product_packaging_profile_media_deleted');
        return back()->with('success','包装图片已删除');
    }

    public function media(Request $request, ProductPackagingProfileMedia $media)
    {
        $user=$request->user();
        abort_unless($user && ($user->can('products.view') || $user->can('products.operate') || $user->can('inventory.packaging.submit') || $user->can('inventory.packaging.review') || $user->can('inventory.view')),403);
        abort_unless(Storage::disk($media->disk)->exists($media->path),404);
        return Storage::disk($media->disk)->response($media->path,$media->original_name,['Content-Type'=>$media->mime_type,'Cache-Control'=>'private, no-store'],'inline');
    }


}
