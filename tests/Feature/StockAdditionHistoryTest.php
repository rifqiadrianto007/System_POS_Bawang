<?php

use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\AverageCostService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('lists, updates, and deletes stock addition history while correcting batch and ledger balances', function () {
    $owner = User::factory()->create(['role' => 'owner']);
    $token = $owner->createToken('stock-history')->plainTextToken;
    $supplier = Supplier::query()->create(['name' => 'Pemasok Riwayat']);
    $product = Product::query()->create(['name' => 'Merah Riwayat', 'jenis' => 'merah', 'price_retail' => 27000, 'price_5kg' => 23000]);
    $purchase = $this->withToken($token)->postJson('/api/v1/purchases', [
        'supplier_id' => $supplier->id, 'purchased_at' => now('Asia/Jakarta')->toDateString(), 'jenis' => 'merah',
        'gross_weight_kg' => '100.000', 'price_per_kg' => 21000,
    ])->assertCreated()->json('data');
    $addition = $this->withToken($token)->postJson('/api/v1/stock-additions', [
        'batch_id' => $purchase['id'], 'product_id' => $product->id, 'weight_kg' => '10.000',
    ])->assertCreated()->json('data');

    $this->withToken($token)->getJson('/api/v1/stock-additions')->assertOk()
        ->assertJsonPath('data.0.id', $addition['id'])->assertJsonPath('data.0.product_name', 'Merah Riwayat')
        ->assertJsonPath('data.0.batch_code', $purchase['code'])->assertJsonPath('data.0.weight_kg', '10.000');

    $this->withToken($token)->putJson('/api/v1/stock-additions/'.$addition['id'], [
        'weight_kg' => '7.500', 'added_at' => '2026-11-25',
    ])->assertOk()->assertJsonPath('data.weight_kg', '7.500')->assertJsonPath('data.added_at', '2026-11-25');
    expect(app(AverageCostService::class)->stock($product)['stock_kg'])->toBe('7.500');
    $this->withToken($token)->getJson('/api/v1/purchases/'.$purchase['id'])->assertOk()
        ->assertJsonPath('data.added_weight_kg', '7.500')->assertJsonPath('data.remaining_weight_kg', '92.500');

    $this->withToken($token)->deleteJson('/api/v1/stock-additions/'.$addition['id'])->assertOk();
    expect(app(AverageCostService::class)->stock($product)['stock_kg'])->toBe('0.000')
        ->and(StockMovement::query()->where('ref_id', $addition['id'])->where('type', 'in_sort_reversal')->exists())->toBeTrue();
    $this->withToken($token)->getJson('/api/v1/purchases/'.$purchase['id'])->assertOk()
        ->assertJsonPath('data.added_weight_kg', '0.000')->assertJsonPath('data.remaining_weight_kg', '100.000');
});

it('rejects stock addition history changes after batch sorting is finished and for cashiers', function () {
    $owner = User::factory()->create(['role' => 'owner']);
    $token = $owner->createToken('stock-history-lock')->plainTextToken;
    $supplier = Supplier::query()->create(['name' => 'Pemasok Terkunci']);
    $product = Product::query()->create(['name' => 'Merah Terkunci', 'jenis' => 'merah', 'price_retail' => 27000, 'price_5kg' => 23000]);
    $purchase = Purchase::query()->create(['code' => 'KLK-261201-001', 'supplier_id' => $supplier->id, 'purchased_at' => now()->toDateString(),
        'jenis' => 'merah', 'gross_weight_kg' => '10.000', 'price_per_kg' => 21000, 'total_cost' => 210000, 'created_by' => $owner->id,
        'sorted_finished_at' => now()]);
    $additionId = DB::table('stock_additions')->insertGetId(['purchase_id' => $purchase->id, 'product_id' => $product->id,
        'weight_kg' => '1.000', 'added_at' => now()->toDateString(), 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->withToken($token)->putJson('/api/v1/stock-additions/'.$additionId, ['weight_kg' => '2.000'])->assertStatus(409);
    $this->withToken($token)->deleteJson('/api/v1/stock-additions/'.$additionId)->assertStatus(409);
    $cashier = User::factory()->create(['role' => 'kasir']);
    $this->actingAs($cashier, 'sanctum')->getJson('/api/v1/stock-additions')->assertForbidden();
});

it('recalculates provisional cogs from the remaining stock addition history', function () {
    $owner = User::factory()->create(['role' => 'owner']);
    $token = $owner->createToken('stock-history-hpp')->plainTextToken;
    $supplier = Supplier::query()->create(['name' => 'Pemasok HPP Riwayat']);
    $product = Product::query()->create(['name' => 'Merah HPP Riwayat', 'jenis' => 'merah', 'price_retail' => 27000,
        'price_5kg' => 23000, 'last_unit_cost' => 20000]);
    $purchase = $this->withToken($token)->postJson('/api/v1/purchases', [
        'supplier_id' => $supplier->id, 'purchased_at' => now('Asia/Jakarta')->toDateString(), 'jenis' => 'merah',
        'gross_weight_kg' => '10.000', 'price_per_kg' => 22000,
    ])->assertCreated()->json('data');
    $cashier = User::factory()->create(['role' => 'kasir']);
    $transaction = app(TransactionService::class)->create([
        'client_uuid' => 'ac44ab00-0011-4000-8000-000000000001', 'customer_category' => 'ecer',
        'items' => [['product_id' => $product->id, 'weight_kg' => '2.000']],
        'payment_method' => 'cash', 'final_total' => 54000, 'amount_paid' => 54000,
    ], $cashier->id);
    $item = $transaction->items()->firstOrFail();
    $addition = $this->withToken($token)->postJson('/api/v1/stock-additions', [
        'batch_id' => $purchase['id'], 'product_id' => $product->id, 'weight_kg' => '1.000',
    ])->assertCreated()->json('data');
    expect((int) $item->fresh()->cogs)->toBe(42000)->and($transaction->fresh()->hpp_provisional)->toBeTrue();

    $this->withToken($token)->putJson('/api/v1/stock-additions/'.$addition['id'], ['weight_kg' => '0.500'])->assertOk();
    expect((int) $item->fresh()->cogs)->toBe(41000)
        ->and($item->fresh()->shortfall_resolved_kg)->toBe('0.500')
        ->and($transaction->fresh()->hpp_provisional)->toBeTrue();

    $this->withToken($token)->deleteJson('/api/v1/stock-additions/'.$addition['id'])->assertOk();
    expect((int) $item->fresh()->cogs)->toBe(40000)
        ->and($item->fresh()->shortfall_resolved_kg)->toBe('0.000')
        ->and($transaction->fresh()->hpp_provisional)->toBeTrue()
        ->and(app(AverageCostService::class)->stock($product)['stock_kg'])->toBe('-2.000');
});
