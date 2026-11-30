<?php

namespace Tests\Feature;

use App\Models\Master\ConsumableItem;
use App\Models\Master\Ticket;
use Tests\TestCase;

class AtkRtkStockPanelTest extends TestCase
{
    public function test_empty_small_warehouse_has_a_visible_transfer_action_with_recommended_quantity(): void
    {
        [$ticket, $item] = $this->stock(0, 5, 25);
        $url = route('bum.transfers', ['item_id' => $item->id, 'large_qty' => 3, 'return_ticket_id' => $ticket->id]);

        $this->view('ticket.partials.atk-rtk-stock', ['ticket' => $ticket, 'consumableItems' => collect([$item])])
            ->assertSee('Gudang Kecil kosong')->assertSee('Barang belum siap diserahkan.')
            ->assertSee('Ambil dari Gudang Besar')->assertSee(e($url), false)
            ->assertDontSee('<table', false);
    }

    public function test_transfer_recommendation_is_capped_at_available_big_warehouse_stock(): void
    {
        [$ticket, $item] = $this->stock(1, 1, 25);
        $url = route('bum.transfers', ['item_id' => $item->id, 'large_qty' => 1, 'return_ticket_id' => $ticket->id]);
        $this->view('ticket.partials.atk-rtk-stock', ['ticket' => $ticket, 'consumableItems' => collect([$item])])
            ->assertSee('Stok Gudang Kecil kurang')->assertSee('hanya cukup untuk mengisi sebagian')
            ->assertSee(e($url), false);
    }

    public function test_empty_big_warehouse_only_shows_warning_without_receiving_or_transfer_action(): void
    {
        [$ticket, $item] = $this->stock(0, 0, 5);
        $this->view('ticket.partials.atk-rtk-stock', ['ticket' => $ticket, 'consumableItems' => collect([$item])])
            ->assertSee('Gudang Besar juga kosong.')->assertDontSee('Buka Penerimaan Barang')
            ->assertDontSee('class="btn btn-primary w-100 mt-auto atk-stock-action"', false);
    }

    public function test_sufficient_stock_does_not_suggest_a_transfer(): void
    {
        [$ticket, $item] = $this->stock(10, 5, 5);
        $this->view('ticket.partials.atk-rtk-stock', ['ticket' => $ticket, 'consumableItems' => collect([$item])])
            ->assertSee('Semua stok siap')->assertSee('Siap diserahkan')
            ->assertDontSee('Barang belum siap diserahkan.')->assertDontSee('Ambil dari Gudang Besar');
    }

    private function stock(int $small, int $big, int $requested): array
    {
        $item = (new ConsumableItem)->forceFill([
            'id' => 1, 'name' => 'Pulpen Hitam', 'code' => 'ATK-001', 'small_stock' => $small,
            'current_stock' => $big, 'conversion_qty' => 12, 'large_uom' => 'box', 'small_uom' => 'pcs',
        ]);
        $ticket = (new Ticket)->forceFill(['id' => 9, 'payload' => ['items' => [['item_id' => 1, 'quantity' => $requested]]]]);

        return [$ticket, $item];
    }
}
