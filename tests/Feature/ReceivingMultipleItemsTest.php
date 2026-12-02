<?php

namespace Tests\Feature;

use App\Models\Master\ConsumableItem;
use App\Models\Master\ProcurementReceiving;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReceivingMultipleItemsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->timestamps();
        });
        Schema::create('menus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('order')->default(0);
        });
        (require database_path('migrations/2026_06_17_000001_create_consumable_inventory_tables.php'))->up();
        (require database_path('migrations/2026_07_22_000003_add_two_warehouse_fields_to_consumable_inventory.php'))->up();

        $this->actingAs(User::create([
            'name' => 'Petugas GA', 'email' => 'ga@example.test', 'password' => 'password', 'role' => 'ga',
        ]));
    }

    public function test_one_document_can_receive_multiple_items_and_record_each_stock_movement(): void
    {
        $first = $this->item('ATK-001');
        $second = $this->item('RTK-002');

        $this->post(route('bum.receivings.store'), [
            'vendor_name' => 'Vendor Contoh', 'po_number' => 'PO-001',
            'items' => [
                ['item_id' => $first->id, 'qty_ordered' => 4, 'qty_received' => 0, 'notes' => 'Pulpen'],
                ['item_id' => $second->id, 'qty_ordered' => 6, 'qty_received' => 0, 'notes' => 'Sabun'],
            ],
        ])->assertRedirect(route('bum.receivings', ['create' => 1]))->assertSessionHas('success');

        $receiving = ProcurementReceiving::with('items')->firstOrFail();
        $this->assertCount(2, $receiving->items);
        $this->assertDatabaseCount('procurement_receivings', 1);
        $lines = $receiving->items->keyBy('item_id');
        $this->post(route('bum.receivings.receive', $receiving), [
            'status' => 'PARTIALLY_RECEIVED', 'received_date' => '2026-11-30',
            'items' => [
                $lines[$first->id]->id => ['qty_received' => 4, 'qty_rejected' => 0],
                $lines[$second->id]->id => ['qty_received' => 5, 'qty_rejected' => 1],
            ],
        ])->assertSessionHas('success');

        $this->assertSame(4, $first->fresh()->current_stock);
        $this->assertSame(5, $second->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 2);
        foreach ([$first->id => 4, $second->id => 5] as $id => $qty) {
            $this->assertDatabaseHas('stock_movements', [
                'item_id' => $id, 'qty' => $qty, 'reference_type' => 'procurement_receiving',
                'reference_id' => $receiving->id, 'stock_location' => 'big_warehouse',
            ]);
        }
    }

    public function test_duplicate_items_are_rejected_without_creating_a_document(): void
    {
        $item = $this->item('ATK-001');
        $this->post(route('bum.receivings.store'), ['items' => [
            ['item_id' => $item->id, 'qty_ordered' => 1],
            ['item_id' => $item->id, 'qty_ordered' => 2],
        ]])->assertSessionHasErrors('items.0.item_id');
        $this->assertDatabaseCount('procurement_receivings', 0);
        $this->assertDatabaseCount('procurement_receiving_items', 0);
    }

    public function test_received_quantities_at_creation_immediately_enter_stock_and_retries_only_post_the_difference(): void
    {
        $first = $this->item('ATK-001');
        $second = $this->item('RTK-002');
        $this->post(route('bum.receivings.store'), ['items' => [
            ['item_id' => $first->id, 'qty_ordered' => 4, 'qty_received' => 4],
            ['item_id' => $second->id, 'qty_ordered' => 6, 'qty_received' => 3],
        ]])->assertSessionHasNoErrors();

        $receiving = ProcurementReceiving::with('items')->sole();
        $this->assertSame(4, $first->fresh()->current_stock);
        $this->assertSame(3, $second->fresh()->current_stock);
        $this->assertSame(0, $first->fresh()->small_stock);
        $this->assertSame('PARTIALLY_RECEIVED', $receiving->status);
        $this->assertNotNull($receiving->received_date);
        $this->assertDatabaseCount('stock_movements', 2);
        $rows = $receiving->items->mapWithKeys(fn ($line) => [$line->id => ['qty_received' => $line->qty_received, 'qty_rejected' => 0]])->all();
        $body = ['status' => 'PARTIALLY_RECEIVED', 'received_date' => '2026-12-02', 'items' => $rows];
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasNoErrors();
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('stock_movements', 2);
        $secondLine = $receiving->items->firstWhere('item_id', $second->id);
        $body['items'][$secondLine->id]['qty_received'] = 5;
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasNoErrors();
        $this->assertSame(4, $first->fresh()->current_stock);
        $this->assertSame(5, $second->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertDatabaseHas('stock_movements', ['reference_id' => $receiving->id, 'item_id' => $second->id, 'qty' => 2, 'balance_before' => 3, 'balance_after' => 5]);
    }

    public function test_updating_legacy_receiving_posts_only_quantities_missing_from_stock_card(): void
    {
        $item = $this->item('ATK-001');
        $missingItem = $this->item('RTK-002');
        $receiving = ProcurementReceiving::create(['reference_number' => 'RCV-LEGACY', 'status' => 'RECEIVED']);
        $line = $receiving->items()->create(['item_id' => $item->id, 'qty_ordered' => 6, 'qty_received' => 6]);
        $missingLine = $receiving->items()->create(['item_id' => $missingItem->id, 'qty_ordered' => 5, 'qty_received' => 5]);
        app(\App\Services\ConsumableStockService::class)->increase($item, 2, 'procurement_receiving', $receiving->id);

        $this->get(route('bum.receivings'))->assertOk()->assertSee('belum masuk stok Gudang Besar');
        $body = ['status' => 'RECEIVED', 'received_date' => '2026-12-02', 'items' => [
            $line->id => ['qty_received' => 6, 'qty_rejected' => 0],
            $missingLine->id => ['qty_received' => 5, 'qty_rejected' => 0],
        ]];
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasNoErrors();
        $this->assertSame(6, $item->fresh()->current_stock);
        $this->assertSame(5, $missingItem->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', ['reference_id' => $receiving->id, 'qty' => 4]);
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertSame(6, $item->fresh()->current_stock);
        $this->get(route('bum.receivings'))->assertOk()->assertDontSee('belum masuk stok Gudang Besar');
    }

    public function test_failure_posting_second_item_rolls_back_document_and_every_stock_movement(): void
    {
        $first = $this->item('ATK-001');
        $full = $this->item('RTK-002');
        $full->update(['current_stock' => 2147483647]);
        $this->post(route('bum.receivings.store'), ['items' => [
            ['item_id' => $first->id, 'qty_ordered' => 2, 'qty_received' => 2],
            ['item_id' => $full->id, 'qty_ordered' => 1, 'qty_received' => 1],
        ]])->assertSessionHasErrors();
        $this->assertSame(0, $first->fresh()->current_stock);
        $this->assertSame(2147483647, $full->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('procurement_receivings', 0);
        $this->assertDatabaseCount('procurement_receiving_items', 0);
    }

    public function test_posted_receipt_cannot_be_lowered_then_increased_to_duplicate_stock(): void
    {
        $item = $this->item('ATK-001');
        $receiving = ProcurementReceiving::create(['reference_number' => 'RCV-POSTED', 'status' => 'RECEIVED']);
        $line = $receiving->items()->create(['item_id' => $item->id, 'qty_ordered' => 6, 'qty_received' => 6]);
        app(\App\Services\ConsumableStockService::class)->increase($item, 6, 'procurement_receiving', $receiving->id);
        $body = ['status' => 'RECEIVED', 'received_date' => '2026-12-02', 'items' => [$line->id => ['qty_received' => 3, 'qty_rejected' => 0]]];
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasErrors('items.'.$line->id.'.qty_received');
        $this->assertSame(6, (int) $line->fresh()->qty_received);
        $body['items'][$line->id]['qty_received'] = 6;
        $this->post(route('bum.receivings.receive', $receiving), $body)->assertSessionHasNoErrors();
        $this->assertSame(6, $item->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_validation_failure_restores_every_item_including_sparse_row_indices(): void
    {
        $first = $this->item('ATK-001');
        $second = $this->item('RTK-002');
        $this->from(route('bum.receivings'))->post(route('bum.receivings.store'), ['items' => [
            0 => ['item_id' => $first->id, 'qty_ordered' => 3, 'notes' => 'Catatan pertama'],
            3 => ['item_id' => $second->id, 'qty_ordered' => -1, 'notes' => 'Catatan kedua'],
        ]])->assertSessionHasErrors('items.3.qty_ordered');

        $this->get(route('bum.receivings'))->assertOk()
            ->assertSee('multiple size="5"', false)
            ->assertSee('name="items[0][item_id]"', false)
            ->assertSee('name="items[3][item_id]"', false)
            ->assertSee('Catatan pertama')->assertSee('Catatan kedua');
        $this->assertDatabaseCount('procurement_receivings', 0);
    }

    private function item(string $code): ConsumableItem
    {
        return ConsumableItem::create([
            'code' => $code, 'name' => 'Barang '.$code, 'category' => 'ATK', 'unit' => 'box',
            'large_uom' => 'box', 'small_uom' => 'pcs', 'conversion_qty' => 12,
            'current_stock' => 0, 'small_stock' => 0, 'is_active' => true,
        ]);
    }
}
