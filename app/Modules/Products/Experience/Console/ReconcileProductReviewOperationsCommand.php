<?php
namespace App\Modules\Products\Experience\Console;
use App\Modules\Products\Application\ProductReviewOperations;
use Illuminate\Console\Command;
final class ReconcileProductReviewOperationsCommand extends Command {
    protected $signature='reviews:reconcile-operations';
    protected $description='Read previously authorized receipt IDs; never retry a mutation.';
    public function handle(ProductReviewOperations $operations):int {
        $n=0;
        if(config('services.woocommerce.review_evidence_write',false))$n+=$operations->reconcilePending(50,'evidence');
        if(config('services.woocommerce.review_delete_enabled',false)){
            $n+=$operations->reconcilePending(50,'trash');
            $n+=$operations->reconcilePending(50,'restore');
        }
        $this->info('Reconciled '.$n.' verified review operation receipts.');
        return self::SUCCESS;
    }
}
