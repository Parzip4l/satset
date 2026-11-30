<?php

namespace Tests\Feature;

use App\Models\Master\ConsumableItem;
use App\Models\Master\StockOpname;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class StockOpnameReportTest extends TestCase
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
        (require database_path('migrations/2026_07_22_000005_add_stock_location_to_stock_opname_items_table.php'))->up();
        $this->actingAs(User::create(['name' => 'Petugas GA', 'email' => 'ga@example.test', 'password' => 'password', 'role' => 'ga']));
    }

    public function test_completed_opname_shows_immediate_and_history_download_links(): void
    {
        $item = $this->item();
        $response = $this->post(route('bum.opnames.store'), [
            'period' => '2026-11', 'notes' => 'Pemeriksaan bulanan', 'items' => [
                ['item_id' => $item->id, 'stock_location' => 'big_warehouse', 'physical_stock' => 8, 'notes' => 'Dua box selisih'],
                ['item_id' => $item->id, 'stock_location' => 'small_warehouse', 'physical_stock' => 22],
            ],
        ]);
        $opname = StockOpname::firstOrFail();
        $response->assertRedirect(route('bum.opnames'))->assertSessionHas('opname_report_id', $opname->id);
        $this->assertSame(8, $item->fresh()->current_stock);
        $this->assertSame(22, $item->fresh()->small_stock);
        $this->get(route('bum.opnames'))->assertOk()
            ->assertSee(route('bum.opnames.report', $opname), false)
            ->assertSee('Unduh Laporan PDF')->assertSee('Unduh Rekap Bulanan')
            ->assertDontSee('bootstrap.Modal.getOrCreateInstance(modalElement).show();', false);
    }

    public function test_pdf_download_uses_recorded_counts_even_after_stock_changes(): void
    {
        $opname = $this->opname();
        $item = $opname->items->first()->item;
        $item->update(['current_stock' => 99, 'small_stock' => 100]);
        $report = null;
        View::composer('bum.opname-report', function ($view) use (&$report) {
            $report = $view->getData();
        });

        $response = $this->get(route('bum.opnames.report', $opname));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="stock-opname-2026-11-'.$opname->id.'.pdf"');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertSame(10, $report['rows'][0]['system_stock']);
        $this->assertSame(8, $report['rows'][0]['physical_stock']);
        $this->assertSame(-2, $report['rows'][0]['variance']);
        $this->assertSame('Gudang Besar', $report['rows'][0]['warehouse']);
        $this->assertSame('box', $report['rows'][0]['uom']);
        $this->assertSame('Petugas GA', $report['rows'][0]['creator']);
        $this->assertSame('Dua box selisih', $report['rows'][0]['notes']);
    }

    public function test_monthly_pdf_only_includes_completed_opnames_for_selected_period(): void
    {
        $first = $this->opname();
        $second = $this->opname();
        $this->opname('2026-10');
        $this->opname('2026-11', 'DRAFT');
        $report = null;
        View::composer('bum.opname-report', function ($view) use (&$report) {
            $report = $view->getData();
        });
        $response = $this->get(route('bum.opnames.report-period', ['period' => '2026-11']));

        $response->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="rekap-stock-opname-2026-11.pdf"');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertSame([$first->id, $second->id], $report['opnames']->modelKeys());
        $this->assertSame(['documents' => 2, 'counted' => 4, 'matched' => 2, 'different' => 2], $report['summary']);
        $this->assertSame('Gudang Kecil', $report['rows'][1]['warehouse']);
        $this->assertSame('pcs', $report['rows'][1]['uom']);
    }

    public function test_report_validates_period_and_rejects_unfinished_or_missing_opname(): void
    {
        $draft = $this->opname('2026-11', 'DRAFT');
        $this->get(route('bum.opnames.report', $draft))->assertNotFound();
        $this->get(route('bum.opnames.report', 999))->assertNotFound();
        $this->from(route('bum.opnames'))->get(route('bum.opnames.report-period', ['period' => '2026-13']))
            ->assertRedirect(route('bum.opnames'))->assertSessionHasErrors('period');
        $this->from(route('bum.opnames'))->get(route('bum.opnames.report-period', ['period' => '2026-09']))
            ->assertRedirect(route('bum.opnames'))->assertSessionHas('error');
    }

    public function test_requester_cannot_download_either_report(): void
    {
        $opname = $this->opname();
        $this->actingAs(User::create(['name' => 'Pelapor', 'email' => 'pelapor@example.test', 'password' => 'password', 'role' => 'pelapor']));
        $this->get(route('bum.opnames.report', $opname))->assertForbidden();
        $this->get(route('bum.opnames.report-period', ['period' => '2026-11']))->assertForbidden();
    }

    private function opname(string $period = '2026-11', string $status = 'CLOSED'): StockOpname
    {
        $item = $this->item();
        $opname = StockOpname::create(['period' => $period, 'status' => $status, 'notes' => 'Pemeriksaan bulanan', 'created_by' => auth()->id()]);
        foreach ([['big_warehouse', 10, 8, -2], ['small_warehouse', 20, 20, 0]] as [$location, $system, $physical, $variance]) {
            $opname->items()->create(['item_id' => $item->id, 'stock_location' => $location, 'system_stock' => $system, 'physical_stock' => $physical, 'variance' => $variance, 'notes' => $variance ? 'Dua box selisih' : null]);
        }

        return $opname;
    }

    private function item(): ConsumableItem
    {
        return ConsumableItem::create([
            'code' => 'ATK-'.ConsumableItem::count(), 'name' => 'Pulpen Hitam', 'category' => 'ATK', 'unit' => 'box',
            'large_uom' => 'box', 'small_uom' => 'pcs', 'conversion_qty' => 12, 'current_stock' => 10, 'small_stock' => 20,
        ]);
    }
}
