<?php

namespace App\Modules\B2b\Experience\Controllers;

use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\PriceListReader;
use App\Modules\B2b\Application\ProductStandardPrice;
use App\Modules\Customers\Application\CompanyService;
use App\Modules\Customers\Domain\Exceptions\InvalidCompanyAttributeException;
use App\Modules\Customers\Infrastructure\Models\Company;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Orders\Application\ChunyiWorkspaceQuote;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PricingController
{
    public function __construct(private readonly PriceBookService $service) {}

    public function page(Request $r)
    {
        $mode = (string) $r->route('mode', 'standard');
        $user = $r->user();
        $partner = $mode === 'partner';
        $dealerPartner = $partner ? OrderCollaborationPartner::query()->whereKey((int) $r->query('partner_id'))->whereIn('code', ['CHUNYI', 'MTZN'])->value('code') : null;
        if ($dealerPartner) {
            $book = app(ChunyiWorkspaceQuote::class)->dealerBook(false, $dealerPartner === 'MTZN' ? 'mtzn' : 'cy');
            abort_unless($book && $this->service->canView($user, $book), 403);

            return redirect('/b2b/dealers?book_id='.$book->id);
        }

        abort_unless($partner ? ($user->can('b2b.partner.view') || $user->can('b2b.approve')) : ($user->can('b2b.view') && ($mode !== 'approvals' || $user->can('b2b.approve'))), 403);

        return Inertia::render('B2b/Index', ['mode' => $mode, 'partnerId' => $partner ? (int) $r->query('partner_id') : null, 'dealerBookId' => $mode === 'dealer' ? (int) $r->query('book_id') : null,
            'canB2bOperate' => $user->can('b2b.operate'), 'canPartnerOperate' => $user->can('b2b.partner.operate'),
            'walletEnabled' => config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 'canApprove' => $user->can('b2b.approve'), 'canProductOperate' => $user->can('products.operate')]);
    }

    public function books(Request $r)
    {
        $user = $r->user();
        abort_unless($user->can('b2b.view') || $user->can('b2b.partner.view') || $user->can('b2b.approve'), 403);
        $kind = $r->validate(['kind' => 'required|in:standard,dealer,partner,approvals'])['kind'];
        $q = DB::table('b2b_price_books');
        if ($kind === 'approvals') {
            abort_unless($user->can('b2b.approve'), 403);
            $q->whereNotNull('pending_revision_id');
        } else {
            $q->where('kind', $kind);
        }
        // Restrict dealer reads to canonical company owner, except independent reviewers.
        if (! $user->can('b2b.approve') && $kind === 'dealer') {
            $q->whereIn('company_id', Company::query()->where('owner_id', $user->id)->whereNull('archived_at')->select('id'));
        }
        $rows = $q->orderBy('id')->limit(500)->get()->filter(fn ($b) => $this->service->canView($user, $b))->map(fn ($b) => $this->service->summary($b))->values();

        return response()->json(['books' => $rows]);
    }

    public function entities(Request $r)
    {
        $data = $r->validate(['kind' => 'required|in:dealer,partner', 'search' => 'nullable|string|max:100']);
        $user = $r->user();
        $search = $data['search'] ?? '';
        if ($data['kind'] === 'dealer') {
            abort_unless($user->can('b2b.view'), 403);
            $q = Company::query()->whereNull('archived_at')->when(! $user->can('b2b.approve'), fn ($q) => $q->where('owner_id', $user->id));
            $rows = $q->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))->orderBy('name')->limit(100)->get(['id', 'name', 'country_code', 'owner_id']);
        } else {
            abort_unless($user->can('b2b.partner.view') || $user->can('b2b.approve'), 403);
            $rows = OrderCollaborationPartner::query()->where('is_active', true)->whereNotIn('code', ['CHUNYI', 'MTZN'])->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))->orderBy('name')->limit(100)->get(['id', 'name', 'code']);
        }

        return response()->json(['entities' => $rows]);
    }

    public function createCompany(Request $r)
    {
        abort_unless($r->user()->can('b2b.view') && $r->user()->can('b2b.operate'), 403);
        $d = $r->validate(['name' => 'required|string|max:255', 'country_code' => 'nullable|string|size:2', 'website_url' => 'nullable|url:http,https|max:500']);
        $initialize = $r->boolean('initialize_book');
        $result = DB::transaction(function () use ($d, $r, $initialize) {
            abort_if(Company::query()->whereNull('archived_at')->whereRaw('LOWER(name) = ?', [mb_strtolower($d['name'])])->exists(), 422, '已有同名公司，请使用现有档案。');
            try {
                $c = app(CompanyService::class)->create([...$d, 'owner_id' => $r->user()->id], $r->user());
            } catch (InvalidCompanyAttributeException) {
                throw ValidationException::withMessages(['company' => '国家或网站格式无效，请核对公司档案。']);
            }

            return ['entity' => $c->only(['id', 'name', 'country_code', 'owner_id']),
                'book' => $initialize ? $this->service->summary($this->service->createBook($r->user(), 'dealer', $c->id)) : null];
        });

        return response()->json($result, 201);
    }

    public function createBook(Request $r)
    {
        $d = $r->validate(['kind' => 'required|in:dealer,partner', 'entity_id' => 'required|integer|min:1']);

        return response()->json(['book' => $this->service->summary($this->service->createBook($r->user(), $d['kind'], (int) $d['entity_id']))], 201);
    }

    public function show(Request $r, int $book)
    {
        $b = $this->service->book($book);
        abort_unless($this->service->canView($r->user(), $b), 403);
        $published = $this->service->revision($b);
        $pending = $this->service->revision($b, 'pending');
        $format = fn ($v) => $v ? ['id' => (int) $v->id, 'payload' => $this->service->effectivePayload($b, $v), 'submitted_by' => (int) $v->submitted_by, 'reviewed_at' => $v->reviewed_at] : null;

        return response()->json(['book' => $this->service->summary($b), 'published' => $format($published), 'pending' => $format($pending), 'can_edit' => $this->service->canEdit($r->user(), $b),
            'dropshipping_cost_basis' => $b->kind === 'standard' ? PriceBookService::DROPSHIPPING_COSTS : null,
            'cost_details_url' => $b->kind === 'standard' && $r->user()->can('analysis.view') ? route('accounting.order-costs', [], false) : null,
            'default_terms' => $b->kind === 'dealer' && ! $published ? $this->service->approvedCatalogue()['terms'] : [],
            'warehouses' => $b->kind === 'standard' ? [] : collect(app(InventoryAvailabilityReader::class)->activeWarehouses())->map(fn ($w) => ['id' => $w['id'], 'name' => $w['name']])->values()]);
    }

    /** New derived price list; archived XLS/XLSX originals are never rewritten. */
    public function export(Request $r, int $book)
    {
        $b = $this->service->book($book);
        abort_unless(in_array($b->kind, ['standard', 'dealer'], true) && $this->service->canView($r->user(), $b), 403);
        $brand = $r->validate(['brand' => 'nullable|in:BYL,MOMONII'])['brand'] ?? null;
        $revision = $this->service->revision($b) ?? abort(409, '尚未发布报价。');
        $payload = $this->service->effectivePayload($b, $revision);
        $rows = collect($payload['rows']);
        $live = Product::query()->businessCatalog()->where('is_active', true)->whereIn('id', $rows->pluck('product_id'))->pluck('sku', 'id');
        $rows = $rows->filter(fn ($row) => $live->get($row['product_id']) === $row['sku'] && (! $brand || PriceBookService::catalogueBrand($row) === $brand));
        $standard = $b->kind === 'standard';
        $drop = ($payload['policy']['price_mode'] ?? 'dealer') === 'dropshipping';
        $visible = PriceBookService::visiblePriceColumns($b, $payload);
        $showUnit = ! $standard && in_array($drop ? 'dropshipping_price' : 'unit_price', $visible, true);
        $columns = array_intersect_key(['msrp' => 'MSRP (USD)', 'wholesale_price' => 'Wholesale (USD)', 'distributor_price' => 'Distributor (USD)', 'dropshipping_price' => 'Dropshipping (USD)'], array_flip(array_diff($visible, $drop ? ['dropshipping_price'] : [])));
        $sheetBook = new Spreadsheet;
        $sheet = $sheetBook->getActiveSheet();
        $sheet->setTitle('Price list');
        $headers = ['SKU', 'Product', ...array_values($columns), ...($showUnit ? [$drop ? 'Dropshipping Price (USD)' : 'Your Price (USD)'] : []), ...($standard || $drop ? ['Dropshipping MOQ', 'Shipping'] : ['MOQ'])];
        $sheet->fromArray($headers, null, 'A1');
        $rowNum = 2;
        foreach ($rows as $row) {
            $values = [$row['sku'], $row['name']];
            $tiers = $standard ? $row : ($row['public_tiers'] ?? []);
            foreach (array_keys($columns) as $key) {
                $values[] = $tiers[$key] ?? '';
            }
            if ($showUnit) {
                $values[] = $row['unit_price'];
            }
            if ($standard || $drop) {
                $values[] = '1';
                $values[] = 'Actual shipping charged separately';
            } else {
                $values[] = (string) ($row['moq'] ?? '');
            }
            foreach ($values as $i => $value) {
                $cell = Coordinate::stringFromColumnIndex($i + 1).$rowNum;
                $priceEnd = 2 + count($columns) + ($showUnit ? 1 : 0);
                if ($i >= 2 && $i < $priceEnd && $value !== '') {
                    $sheet->setCellValueExplicit($cell, (float) $value, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('0.00');
                } else {
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                }
            }
            $rowNum++;
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->freezePane('C2');
        $sheet->setAutoFilter("A1:{$last}".max(1, $rowNum - 1));
        foreach (range(1, count($headers)) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setWidth($i === 2 ? 38 : 24);
        }

        return response()->streamDownload(function () use ($sheetBook) {
            try {
                (new Xlsx($sheetBook))->save('php://output');
            } finally {
                $sheetBook->disconnectWorksheets();
            }
        }, 'B2B-'.($brand ?? $b->kind).'-V'.$revision->id.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function brandShares(Request $r)
    {
        return response()->json(['brands' => $this->service->brandShares($r->user())]);
    }

    public function issueBrandShare(Request $r)
    {
        $brand = $r->validate(['brand' => 'required|in:BYL,MOMONII'])['brand'];
        $this->service->issueBrandShare($r->user(), $brand);

        return response()->json(['path' => '/b2b/share/'.($brand === 'BYL' ? 'global' : 'm')])->header('Cache-Control', 'private, no-store');
    }

    public function approvedCatalogue(Request $r)
    {
        abort_unless($r->user()->can('b2b.view'), 403);

        return response()->json($this->service->approvedCatalogue());
    }

    public function products(Request $r)
    {
        abort_unless($r->user()->can('b2b.view') || $r->user()->can('b2b.partner.view'), 403);
        $d = $r->validate(['search' => 'required|string|min:1|max:100', 'kind' => 'required|in:standard,dealer,partner']);
        abort_unless($d['kind'] === 'partner' ? $r->user()->can('b2b.partner.view') : $r->user()->can('b2b.view'), 403);
        $products = Product::query()->businessCatalog()->where('is_active', true)->whereNotNull('sku')
            ->where(fn ($q) => $q->where('sku', 'like', '%'.$d['search'].'%')->orWhere('name', 'like', '%'.$d['search'].'%'))
            ->orderBy('sku')->limit(50)->get(['id', 'sku', 'name', 'brand']);
        $refs = $this->service->references($products->pluck('id')->all());
        if ($d['kind'] === 'partner') {
            foreach ($refs as &$ref) {
                unset($ref['dropshipping_price']);
            }
            unset($ref);
        }

        return response()->json(['products' => $products->map(fn ($p) => [...$p->only(['id', 'sku', 'name', 'brand']), 'reference' => $refs[(string) $p->id] ?? null])]);
    }

    public function submitProduct(Request $r, int $product)
    {
        $p = Product::query()->businessCatalog()->where('is_active', true)->findOrFail($product);

        return response()->json(['revision_id' => app(ProductStandardPrice::class)->submit($r->user(), $p, $r->all())], 201);
    }

    public function importPreview(Request $r, PriceListReader $reader)
    {
        abort_unless($r->user()->can('b2b.view') && $r->user()->can('b2b.operate'), 403);
        $d = $r->validate(['file' => 'required|file|extensions:xls,xlsx|max:40960']);

        return response()->json($reader->read($d['file']));
    }

    public function submit(Request $r, int $book)
    {
        $r->validate(['base_revision_id' => 'nullable|integer|min:1']);

        return response()->json(['revision_id' => $this->service->submit($r->user(), $book, $r->all())], 201);
    }

    public function review(Request $r, int $book)
    {
        $d = $r->validate(['revision_id' => 'required|integer|min:1', 'approve' => 'required|boolean', 'note' => 'required|string|max:500']);
        $this->service->review($r->user(), $book, (int) $d['revision_id'], (bool) $d['approve'], $d['note']);

        return response()->json(['ok' => true]);
    }

    public function share(Request $r, int $book)
    {
        $d = $r->validate(['revoke' => 'required|boolean', 'reuse' => 'sometimes|boolean']);
        $token = $this->service->share($r->user(), $book, (bool) $d['revoke'], ['period' => $r->input('period', 'forever'), 'expires_on' => $r->input('expires_on'), 'reuse' => $d['reuse'] ?? false]);

        return response()->json(['path' => $token ? $this->service->sharePath($book, $token) : null])->header('Cache-Control', 'private, no-store');
    }

    public function updateShareExpiry(Request $r, int $book)
    {
        return response()->json(['book' => $this->service->updateShareExpiry($r->user(), $book, $r->only(['period', 'expires_on']))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function existingShare(Request $r, int $book)
    {
        $token = $this->service->existingShare($r->user(), $book);

        return response()->json(['path' => $this->service->sharePath($book, $token)])
            ->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function configureShortShare(Request $r, int $book)
    {
        return response()->json(['book' => $this->service->configureShortShare($r->user(), $book, $r->all())])->header('Cache-Control', 'private, no-store');
    }

    private function authorizePublicShare(Request $r, bool $allowUnlock): array
    {
        $d = $r->validate([
            'slug' => 'nullable|string|max:48',
            'token' => 'nullable|string|max:64',
            'share_id' => 'nullable|string|regex:/^[0-9a-f]{24}$/D',
            'password' => 'nullable|string|max:72',
        ]);
        $slug = $d['slug'] ?? null;
        $token = $slug === null ? ($d['token'] ?? null) : null;
        $book = $this->service->publicShareBook($slug, $token, $d['share_id'] ?? null);
        if ($book->share_password_hash) {
            $key = 'b2b_share_unlock.'.$book->id;
            $grant = hash('sha256', $book->share_digest.'|'.$book->share_slug.'|'.$book->share_password_hash);
            $saved = $r->session()->get($key);
            if (! is_string($saved) || ! hash_equals($grant, $saved)) {
                if (! $allowUnlock || ! isset($d['password']) || strlen($d['password']) > 72 || ! Hash::check($d['password'], $book->share_password_hash)) {
                    abort(401, 'Password required or incorrect.');
                }
                $r->session()->put($key, $grant);
            }
        }

        return [$this->service->publicShareToken($book, $token), $slug === null ? ($d['share_id'] ?? null) : null];
    }

    public function sharedPage(?string $shareId = null)
    {
        $nonce = Str::random(40);

        return response()->view('b2b.shared', ['nonce' => $nonce, 'shareId' => $shareId])->withHeaders([
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'unsafe-inline'; img-src 'self' blob: https://beyourlover.com https://www.beyourlover.com; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function sharedData(Request $r)
    {
        try {
            [$token, $shareId] = $this->authorizePublicShare($r, true);
            $data = $this->service->shared($token, $shareId);
        } catch (NotFoundHttpException) {
            return response()->json(['message' => '链接无效、过期或已撤销。'], 404)->header('Cache-Control', 'private, no-store');
        }

        return response()->json($data)->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function sharedImage(Request $r)
    {
        $data = $r->validate(['sku' => 'required|string|max:100']);
        [$token, $shareId] = $this->authorizePublicShare($r, false);
        $media = $this->service->sharedImage($token, $data['sku'], $shareId);

        return Storage::disk('local')->response($media->storage_path, null, [
            'Content-Type' => $media->mime_type, 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
