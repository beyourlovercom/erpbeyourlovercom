<?php
namespace App\Modules\Finance\Application;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Contracts\Auth\Authenticatable;

final class BillingManagerScope
{
    /** Owner-approved role policy for monthly original files only. */
    private const FULL_ORIGINAL_ROLES = ['role_preset_logistics','role_preset_operations','role_preset_administrator','super_admin'];

    public function managesAllOriginals(Authenticatable $user):bool
    {
        return $user instanceof User && $user->is_active && !DealerAccountAccess::external($user)
            && $user->loadMissing('roles')->roles->contains(fn ($r)=>in_array($r->key,self::FULL_ORIGINAL_ROLES,true));
    }

    public function financeCodes(Authenticatable $user):array
    {
        abort_unless($user->is_active,403);
        if($user->can('billing.review')||$user->can('billing.monitor'))return config('billing_manager.codes');
        return [...($user->can('billing.domestic')?['FACTORY']:[]),...($user->can('billing.overseas')?array_values(array_diff(config('billing_manager.codes'),['FACTORY'])):[])];
    }

    public function codes(Authenticatable $user):array
    {
        abort_unless($user->is_active,403);
        if(!$this->managesAllOriginals($user))return $this->financeCodes($user);
        $active=Warehouse::query()->where('is_active',true)->whereNotNull('code')->where('code','!=','')->orderBy('code')->pluck('code')->all();
        return array_values(array_unique([...config('billing_manager.codes'),...$active]));
    }

    public function canReview(Authenticatable $user):bool
    {
        return $user->can('billing.review')||$this->managesAllOriginals($user);
    }

    public function canOriginal(Authenticatable $user,string $code):bool
    {
        return $this->canReview($user)||$this->canUpload($user,$code);
    }
    public function canUpload(Authenticatable $user,string $code):bool
    {
        if($this->managesAllOriginals($user))return in_array($code,$this->codes($user),true);
        return in_array($code,config('billing_manager.codes'),true)&&($code==='FACTORY'?$user->can('billing.domestic'):$user->can('billing.overseas'));
    }
    public function warehouse(Authenticatable $user,int $id,string $action='view'):Warehouse
    {
        $finance=$action==='finance-review';
        $w=Warehouse::query()->whereKey($id)->whereIn('code',$finance?$this->financeCodes($user):$this->codes($user))->firstOrFail();
        abort_unless(match($action){
            'original'=>$this->canOriginal($user,$w->code),
            'upload'=>$this->canUpload($user,$w->code),
            'review'=>$this->canReview($user),
            'finance-review'=>$user->can('billing.review'),
            default=>true
        },403);
        return $w;
    }
}
