<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\ProductActions;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Domain\Reports\CurrentStock;
use App\Domain\Reports\StockRegister;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\ProductResource;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ProductController extends Controller
{
    public function __construct(private readonly ProductActions $actions) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'code' => ['nullable', 'string', 'max:40'],
            'barcode' => ['nullable', 'string', 'max:64'],
            'category_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'in:goods,service'],
            'unit_id' => ['required', 'integer'],
            'hsn_sac' => ['nullable', 'string', 'max:8'],
            'gst_rate' => ['required', 'numeric'],
            'purchase_rate' => ['nullable', 'numeric', 'min:0'],
            'sales_rate' => ['nullable', 'numeric', 'min:0'],
            'rate_includes_tax' => ['nullable', 'boolean'],
            'opening_qty' => ['nullable', 'numeric', 'min:0'],
            'opening_rate' => ['nullable', 'numeric', 'min:0'],
            'min_stock_alert' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /** Adds current_stock to each product. @param \Illuminate\Support\Collection<int, Product> $products */
    public static function withStock($products): void
    {
        $ids = $products->pluck('id')->all();
        $rows = StockMovement::query()->whereIn('product_id', $ids)->groupBy('product_id')
            ->selectRaw("product_id, SUM(CASE WHEN direction='in' THEN qty ELSE -qty END) as q")->pluck('q', 'product_id');
        $products->each(fn (Product $p) => $p->current_stock = Money::of((string) ($rows[$p->id] ?? '0')));
    }

    public function index(Request $request, Company $company): JsonResponse
    {
        $q = Product::query()->with(['category', 'unit'])
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')))
            ->when($request->filled('gst_rate'), fn ($q) => $q->where('gst_rate', $request->string('gst_rate')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = '%'.$request->string('search')->toString().'%';
                $q->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('code', 'like', $s)->orWhere('hsn_sac', 'like', $s)->orWhere('barcode', 'like', $s));
            })
            ->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->orderBy('name');

        if ($request->boolean('low_stock')) {
            $all = $q->whereNotNull('min_stock_alert')->get();
            self::withStock($all);
            $filtered = $all->filter(fn (Product $p) => Money::of($p->current_stock)->isLessThanOrEqualTo(Money::of($p->min_stock_alert)))->values();
            // Same paginated envelope as the normal list, so the app can use one parser.
            $per = ApiResponse::perPage();
            $current = max(1, $request->integer('page', 1));
            $page = new LengthAwarePaginator($filtered->forPage($current, $per)->values(), $filtered->count(), $per, $current);

            return ApiResponse::paginated($page, ProductResource::class, self::totals($filtered->pluck('id')->map(fn ($id) => (int) $id)->all()));
        }

        $totals = self::totals((clone $q)->reorder()->pluck('id')->map(fn ($id) => (int) $id)->all());
        $page = $q->paginate(ApiResponse::perPage());
        self::withStock($page->getCollection());

        return ApiResponse::paginated($page, ProductResource::class, $totals);
    }

    /** FIFO stock value of the filtered products as of today (T-106). @param list<int> $ids @return array<string, mixed> */
    private static function totals(array $ids): array
    {
        $pos = $ids === [] ? [] : app(FifoStockService::class)->positionAsOf(now()->toDateString(), $ids);

        return ['count' => count($ids), 'stock_value' => Money::str(Money::sum(array_map(fn ($p) => $p['value'], $pos)))];
    }

    public function show(Company $company, Product $product): JsonResponse
    {
        $product->load(['category', 'unit']);
        self::withStock(collect([$product]));

        return ApiResponse::data(new ProductResource($product));
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $data = $this->check($request->validate(self::rules()));
        $product = $this->actions->save($data)->load(['category', 'unit']);
        self::withStock(collect([$product]));

        return ApiResponse::data(new ProductResource($product), status: 201);
    }

    public function update(Request $request, Company $company, Product $product): JsonResponse
    {
        $data = $this->check($request->validate(self::rules()));
        $product = $this->actions->save($data, $product)->load(['category', 'unit']);
        self::withStock(collect([$product]));

        return ApiResponse::data(new ProductResource($product));
    }

    public function destroy(Company $company, Product $product): JsonResponse
    {
        $this->actions->delete($product);

        return response()->json(null, 204);
    }

    public function stockLedger(Request $request, Company $company, Product $product): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $rows = app(StockRegister::class)->forProduct($product, $data['from'] ?? null, $data['to'] ?? null);

        return ApiResponse::data(...$rows);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function check(array $data): array
    {
        if (! empty($data['category_id']) && ProductCategory::query()->whereKey($data['category_id'])->doesntExist()) {
            throw new DomainException('Category not found.', 'VALIDATION_FAILED', ['category_id' => ['Category not found.']]);
        }
        if (Unit::query()->whereKey($data['unit_id'])->doesntExist()) {
            throw new DomainException('Unit not found.', 'VALIDATION_FAILED', ['unit_id' => ['Unit not found.']]);
        }
        foreach (['gst_rate', 'purchase_rate', 'sales_rate', 'opening_qty', 'opening_rate', 'min_stock_alert'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = (string) $data[$k];
            }
        }

        return $data;
    }

    // Categories & company units.

    public function categories(Company $company): JsonResponse
    {
        return ApiResponse::data(ProductCategory::query()->orderBy('name')->get(['id', 'name', 'parent_id'])->toArray());
    }

    public function storeCategory(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'parent_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('company_id', $company->id)]]);
        if (ProductCategory::query()->where('name', $data['name'])->exists()) {
            throw new DomainException('Category already exists.', 'VALIDATION_FAILED', ['name' => ['Category already exists.']]);
        }
        $c = ProductCategory::query()->create($data);

        return ApiResponse::data($c->only('id', 'name', 'parent_id'), status: 201);
    }

    public function updateCategory(Request $request, Company $company, ProductCategory $category): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'parent_id' => [
            'nullable', 'integer', Rule::exists('product_categories', 'id')->where('company_id', $company->id), Rule::notIn([$category->id]),
        ]]);
        // A category can't sit under itself or under one of its own sub-categories.
        for ($p = $data['parent_id'] ?? null, $seen = 0; $p !== null && $seen < 50; $seen++) {
            if ((int) $p === $category->id) {
                throw new DomainException('A category can not be under its own sub-category.', 'VALIDATION_FAILED', ['parent_id' => ['A category can not be under its own sub-category.']]);
            }
            $p = ProductCategory::query()->whereKey($p)->value('parent_id');
        }
        $category->update($data);

        return ApiResponse::data($category->only('id', 'name', 'parent_id'));
    }

    public function destroyCategory(Company $company, ProductCategory $category): JsonResponse
    {
        DB::transaction(function () use ($category): void {
            Product::query()->where('category_id', $category->id)->update(['category_id' => null]);
            $category->delete();
        });

        return response()->json(null, 204);
    }

    public function units(Company $company): JsonResponse
    {
        return ApiResponse::data(Unit::query()->orderBy('code')->get()->map(fn (Unit $u) => [
            'id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'uqc' => $u->uqc, 'decimals' => $u->decimals, 'is_global' => $u->isGlobal(),
        ])->all());
    }

    public function storeUnit(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10'], 'name' => ['required', 'string', 'max:50'], 'uqc' => ['nullable', 'string', 'max:3'], 'decimals' => ['nullable', 'integer', 'min:0', 'max:3']]);
        $data['code'] = strtoupper($data['code']);
        if (Unit::query()->where('code', $data['code'])->exists()) {
            throw new DomainException('Unit code already exists.', 'VALIDATION_FAILED', ['code' => ['Unit code already exists.']]);
        }
        $u = Unit::query()->create($data + ['decimals' => 0, 'uqc' => 'OTH']);

        return ApiResponse::data(['id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'uqc' => $u->uqc, 'decimals' => $u->decimals, 'is_global' => false], status: 201);
    }

    public function destroyUnit(Company $company, Unit $unit): JsonResponse
    {
        abort_if($unit->isGlobal(), 404);
        if (Product::withTrashed()->where('unit_id', $unit->id)->exists()) {
            throw new DomainException('Unit is used by products.', 'VALIDATION_FAILED');
        }
        $unit->delete();

        return response()->json(null, 204);
    }

    public function stock(Request $request, Company $company): JsonResponse
    {
        $date = $request->validate(['as_of' => ['nullable', 'date']])['as_of'] ?? now()->toDateString();

        return ApiResponse::data(...app(CurrentStock::class)->run(['to' => $date]));
    }
}
