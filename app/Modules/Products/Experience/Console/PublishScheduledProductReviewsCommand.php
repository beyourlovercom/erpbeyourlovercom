<?php
namespace App\Modules\Products\Experience\Console;
use App\Modules\Products\Application\ProductReviewPublicationWorker;
use Illuminate\Console\Command;
final class PublishScheduledProductReviewsCommand extends Command {
    protected $signature='reviews:publish-scheduled';
    protected $description='Publish due source-verified product reviews, only when the independent release switch is enabled.';
    public function handle(ProductReviewPublicationWorker $worker):int {
        if(!config('services.woocommerce.review_publication_enabled',false)){$this->info('Review publication disabled.');return self::SUCCESS;}
        $this->info('Completed '.$worker->runDue().' verified publications.');return self::SUCCESS;
    }
}
