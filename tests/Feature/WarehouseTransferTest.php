<?php

namespace Tests\Feature;

use App\Models\Master\ConsumableItem;
use App\Models\Master\StockMovement;
use App\Models\Master\Ticket;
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
            $table->string('ticket_no')->nullable();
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

    public function test_transfer_from_request_prefills_quantity_and_returns_to_request_with_updated_stock(): void
    {
        $this->actingAs($this->user('ga'));
        $item = $this->item();
        $payload = json_encode(['request_type' => 'atk_rtk', 'workflow_status' => 'STOCK_CHECKED']);
        $id = DB::table('requests')->insertGetId(['ticket_no' => 'ATK-UX-001', 'payload' => $payload]);
        $ticket = Ticket::findOrFail($id);

        $this->get(route('bum.transfers', ['item_id' => $item->id, 'large_qty' => 2, 'return_ticket_id' => $id]))
            ->assertOk()->assertSee('value="2" required', false)
            ->assertSee('name="return_ticket_id" value="'.$id.'"', false)
            ->assertSee('ATK-UX-001')->assertSee('Kembali ke Permintaan');

        $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 2, 'return_ticket_id' => $id])
            ->assertRedirect(route('ticket.show', $ticket))->assertSessionHas('success');
        $this->assertSame(3, $item->fresh()->current_stock);
        $this->assertSame(27, $item->fresh()->small_stock);
        $this->assertSame($payload, DB::table('requests')->where('id', $id)->value('payload'));
        $this->assertDatabaseHas('stock_movements', [
            'reference_type' => 'warehouse_transfer', 'notes' => 'Pengisian stok untuk ATK-UX-001',
        ]);
    }

    public function test_transfer_rejects_return_context_from_another_request_type_without_changing_stock(): void
    {
        $this->actingAs($this->user('ga'));
        $item = $this->item();
        $id = DB::table('requests')->insertGetId(['payload' => json_encode(['request_type' => 'consumption'])]);
        $this->get(route('bum.transfers', ['return_ticket_id' => $id]))->assertForbidden();
        $this->post(route('bum.transfers.store'), ['item_id' => $item->id, 'large_qty' => 1, 'return_ticket_id' => $id])
            ->assertForbidden();
        $this->assertSame(5, $item->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_multiple_items_transfer_together_with_each_conversion_and_paired_history(): void
    {
        $ga = $this->user('ga');
        $this->actingAs($ga);
        $first = $this->item();
        $second = $this->item(['code' => 'RTK-2', 'name' => 'Sabun', 'conversion_qty' => 6, 'small_stock' => 4]);

        $this->post(route('bum.transfers.store'), ['items' => [
            ['item_id' => $second->id, 'large_qty' => 3],
            ['item_id' => $first->id, 'large_qty' => 2],
        ], 'notes' => 'Pengisian sekaligus'])->assertRedirect(route('bum.transfers'))->assertSessionHas('success');

        $this->assertSame(3, $first->fresh()->current_stock);
        $this->assertSame(27, $first->fresh()->small_stock);
        $this->assertSame(2, $second->fresh()->current_stock);
        $this->assertSame(22, $second->fresh()->small_stock);
        $this->assertDatabaseCount('stock_movements', 4);
        $this->assertDatabaseCount('requests', 0);
        $outgoing = StockMovement::with('transferReceipt')->where('movement_type', 'TRANSFER_OUT')->get();
        foreach ($outgoing as $out) {
            $this->assertEquals($out->id, $out->reference_id);
            $this->assertEquals($out->item_id, $out->transferReceipt->item_id);
            $this->assertEquals($ga->id, $out->created_by);
            $this->assertSame('Pengisian sekaligus', $out->notes);
        }
        $this->assertSame(24, (int) $outgoing->firstWhere('item_id', $first->id)->transferReceipt->qty);
        $this->assertSame(18, (int) $outgoing->firstWhere('item_id', $second->id)->transferReceipt->qty);
    }

    public function test_insufficient_stock_on_second_item_rolls_back_every_item_and_restores_input(): void
    {
        $this->actingAs($this->user('ga'));
        $first = $this->item();
        $second = $this->item(['code' => 'RTK-2', 'name' => 'Sabun', 'current_stock' => 0]);
        $rows = [0 => ['item_id' => $first->id, 'large_qty' => 2], 3 => ['item_id' => $second->id, 'large_qty' => 1]];

        $this->from(route('bum.transfers'))->post(route('bum.transfers.store'), ['items' => $rows, 'notes' => 'Tetap tersimpan'])
            ->assertRedirect(route('bum.transfers'))->assertSessionHasErrors('items.3.large_qty')
            ->assertSessionHasInput('items', $rows);

        $this->assertSame(5, $first->fresh()->current_stock);
        $this->assertSame(3, $first->fresh()->small_stock);
        $this->assertSame(0, $second->fresh()->current_stock);
        $this->assertSame(3, $second->fresh()->small_stock);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->get(route('bum.transfers'))->assertOk()
            ->assertSee('name="items[0][item_id]"', false)->assertSee('name="items[3][item_id]"', false)
            ->assertSee('Tetap tersimpan');
    }

    public function test_invalid_duplicate_and_inactive_items_in_a_batch_do_not_move_any_stock(): void
    {
        $this->actingAs($this->user('ga'));
        $first = $this->item();
        $inactive = $this->item(['code' => 'RTK-2', 'is_active' => false]);
        foreach ([
            [['item_id' => $first->id, 'large_qty' => 1], ['item_id' => $first->id, 'large_qty' => 2]],
            [['item_id' => $first->id, 'large_qty' => 1], ['item_id' => $inactive->id, 'large_qty' => 1]],
            [['item_id' => $first->id, 'large_qty' => 1], ['item_id' => $first->id, 'large_qty' => 1.5]],
            [],
        ] as $rows) {
            $this->post(route('bum.transfers.store'), ['items' => $rows])->assertSessionHasErrors();
        }
        $this->assertSame(5, $first->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_failure_writing_second_items_receipt_rolls_back_the_entire_batch(): void
    {
        $this->actingAs($this->user('ga'))->withoutExceptionHandling();
        $first = $this->item();
        $second = $this->item(['code' => 'RTK-2']);
        Event::listen('eloquent.creating: '.StockMovement::class, function (StockMovement $movement) use ($second) {
            if ($movement->movement_type === 'TRANSFER_IN' && $movement->item_id === $second->id) {
                throw new RuntimeException('Second receipt failed');
            }
        });
        try {
            $this->post(route('bum.transfers.store'), ['items' => [
                ['item_id' => $first->id, 'large_qty' => 2], ['item_id' => $second->id, 'large_qty' => 1],
            ]]);
            $this->fail('Expected receipt failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Second receipt failed', $exception->getMessage());
        }
        foreach ([$first, $second] as $item) {
            $this->assertSame(5, $item->fresh()->current_stock);
            $this->assertSame(3, $item->fresh()->small_stock);
        }
        $this->assertDatabaseCount('stock_movements', 0);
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
