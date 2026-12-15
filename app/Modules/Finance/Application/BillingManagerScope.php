<?php
namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Contracts\Auth\Authenticatable;

final class BillingManagerScope
{
    public function codes(Authenticatable $user):array
    {
        abort_unless($user->is_active,403);
        if($user->can('billing.review')||$user->can('billing.monitor'))return config('billing_manager.codes');
        return [...($user->can('billing.domestic')?['FACTORY']:[]),...($user->can('billing.overseas')?array_values(array_diff(config('billing_manager.codes'),['FACTORY'])):[])];
    }
    public function canOriginal(Authenticatable $user,string $code):bool
    {
        return $user->can('billing.review')||$this->canUpload($user,$code);
    }
    public function canUpload(Authenticatable $user,string $code):bool
    {
        return in_array($code,config('billing_manager.codes'),true)&&($code==='FACTORY'?$user->can('billing.domestic'):$user->can('billing.overseas'));
    }
    public function warehouse(Authenticatable $user,int $id,string $action='view'):Warehouse
    {
        $w=Warehouse::query()->whereKey($id)->whereIn('code',$this->codes($user))->firstOrFail();
        abort_unless(match($action){'original'=>$this->canOriginal($user,$w->code),'upload'=>$this->canUpload($user,$w->code),'review'=>$user->can('billing.review'),default=>true},403);
        return $w;
    }
}
