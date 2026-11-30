<?php

namespace Tests\Feature;

use App\Models\Master\ConsumableItem;
use App\Models\Master\StockMovement;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class WarehouseTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->nullable();
            $table->timestamps();
        });
        Schema::create('menus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('order')->default(0);
        });
        Schema::create('requests', function (Blueprint $table) {
            $table->id();
            $table->text('payload')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_06_17_000001_create_consumable_inventory_tables.php'))->up();
        (require database_path('migrations/2026_07_22_000003_add_two_warehouse_fields_to_consumable_inventory.php'))->up();
    }

    public function test_transfer_updates_both_warehouses_and_records_linked_history_without_a_ticket(): void
    {
        $ga = $this->user('ga');
        $item = $this->item();

        $this->actingAs($ga)->post(route('bum.transfers.store'), [
            'item_id' => $item->id, 'large_qty' => 2, 'notes' => 'Pengisian operasional OB/OG',
        ])->assertRedirect(route('bum.transfers'))->assertSessionHas('success');

        $this->assertSame(3, $item->fresh()->current_stock);
        $this->assertSame(27, $item->fresh()->small_stock);
        $this->assertDatabaseCount('requests', 0);
        $this->assertDatabaseCount('stock_movements', 2);
        $out = StockMovement::where('movement_type', 'TRANSFER_OUT')->firstOrFail();
        $in = $out->transferReceipt;
        $this->assertNotNull($in);
        $this->assertEquals($out->id, $out->reference_id);
        $this->assertEquals($out->reference_id, $in->reference_id);
        $this->assertDatabaseHas('stock_movements', [
            'id' => $out->id, 'qty' => 2, 'balance_before' => 5, 'balance_after' => 3,
            'stock_location' => 'big_warehouse', 'balance_uom' => 'box',
            'source_stock_location' => 'big_warehouse', 'destination_stock_location' => 'small_warehouse',
            'created_by' => $ga->id, 'notes' => 'Pengisian operasional OB/OG',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'id' => $in->id, 'qty' => 24, 'balance_before' => 3, 'balance_after' => 27,
            'stock_location' => 'small_warehouse', 'balance_uom' => 'pcs', 'created_by' => $ga->id,
        ]);

        // Historical quantities and UOM must survive later master-data changes.
        $item->update(['conversion_qty' => 6, 'large_uom' => 'dus']);
        $this->get(route('bum.transfers'))
            ->assertOk()->assertSee('Transfer #'.$out->id)->assertSee('2 box → 24 pcs')
            ->assertSee($ga->name)->assertSee('Pengisian operasional OB/OG');
        $this->get(route('bum.stock-card'))->assertOk()->assertSee(route('bum.transfers', ['item_id' => $item->id]), false);
    }

    public function test_insufficient_stock_and_invalid_quantities_do_not_write_history(): void
    {
        $this->actingAs($this->user('ga'));
        $item = $this->item();
        foreach ([6, 0, -1, 1.5, 2147483648] as $qty) {
            $this->from(route('bum.transfers'))->post(route('bum.transfers.store'), [
                'item_id' => $item->id, 'large_qty' => $qty,
            ])->assertRedirect(route('bum.transfers'))->assertSessionHasErrors('large_qty');
        }
        $this->assertSame(5, $item->fresh()->current_stock);
        $this->assertSame(3, $item->fresh()->small_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_inactive_item_and_small_stock_overflow_are_rejected(): void
    {
        $this->actingAs($this->user('ga'));
        $item = $this->item(['is_active' => false]);
        $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 1])
            ->assertSessionHasErrors('item_id');
        $item->update(['is_active' => true, 'small_stock' => 2147483640]);
        $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 1])
            ->assertSessionHasErrors('large_qty');
        $this->assertSame(5, $item->fresh()->current_stock);
        $this->assertSame(2147483640, $item->fresh()->small_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_receipt_failure_rolls_back_stock_and_outgoing_history(): void
    {
        $this->actingAs($this->user('ga'))->withoutExceptionHandling();
        $item = $this->item();
        Event::listen('eloquent.creating: '.StockMovement::class, function (StockMovement $movement) {
            if ($movement->movement_type === 'TRANSFER_IN') {
                throw new RuntimeException('Receipt failed');
            }
        });
        try {
            $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 1]);
            $this->fail('Expected receipt failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Receipt failed', $exception->getMessage());
        }
        $this->assertSame(5, $item->fresh()->current_stock);
        $this->assertSame(3, $item->fresh()->small_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_history_filters_item_and_date_and_pairs_each_transfer_correctly(): void
    {
        $this->actingAs($this->user('ga'));
        $first = $this->item();
        $second = $this->item(['code' => 'RTK-2', 'name' => 'Sabun', 'category' => 'RTK']);
        foreach ([$first, $second] as $item) {
            $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 1])->assertSessionHas('success');
        }
        $this->get(route('bum.transfers', ['item_id' => $first->id, 'date_from' => now()->format('Y-m-d'), 'date_to' => now()->format('Y-m-d')]))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->total() === 1 && $rows[0]->item_id === $first->id && $rows[0]->transferReceipt->item_id === $first->id);
        $this->get(route('bum.transfers', ['date_to' => now()->subDay()->format('Y-m-d')]))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->total() === 0);
    }

    public function test_unauthorized_user_cannot_view_or_create_transfers(): void
    {
        $this->actingAs($this->user('pelapor'));
        $item = $this->item();
        $this->get(route('bum.transfers'))->assertForbidden();
        $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 1])->assertForbidden();
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_old_ticket_transfer_redirects_without_moving_stock_or_changing_ticket(): void
    {
        $this->actingAs($this->user('ga'));
        $item = $this->item();
        $payload = json_encode(['request_type' => 'atk_rtk', 'workflow_status' => 'STOCK_CHECKED']);
        $id = DB::table('requests')->insertGetId(['payload' => $payload]);
        $this->post(route('ticket.atk-rtk.replenish', $id), ['item_id' => $item->id, 'large_qty' => 1])
            ->assertRedirect(route('bum.transfers'));
        $this->assertDatabaseHas('requests', ['id' => $id, 'payload' => $payload]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(5, $item->fresh()->current_stock);
    }

    private function user(string $role): User
    {
        return User::create(['name' => 'Petugas GA', 'email' => $role.'@example.test', 'password' => 'password', 'role' => $role]);
    }

    private function item(array $attributes = []): ConsumableItem
    {
        return ConsumableItem::create(array_merge([
            'code' => 'ATK-1', 'name' => 'Pulpen', 'category' => 'ATK', 'unit' => 'pcs',
            'large_uom' => 'box', 'small_uom' => 'pcs', 'conversion_qty' => 12,
            'current_stock' => 5, 'small_stock' => 3, 'is_active' => true,
        ], $attributes));
    }
}
