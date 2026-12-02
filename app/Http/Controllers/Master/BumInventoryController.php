<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Master\ConsumableItem;
use App\Models\Master\ConsumableUom;
use App\Models\Master\ProcurementReceiving;
use App\Models\Master\ProcurementReceivingItem;
use App\Models\Master\StockMovement;
use App\Models\Master\StockOpname;
use App\Models\Master\Ticket;
use App\Services\ConsumableItemImportService;
use App\Services\ConsumableStockService;
use App\Services\ConsumptionSlaService;
use App\Services\ProcurementReceivingStockService;
use App\Services\StockOpnameReportService;
use App\Support\TicketAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class BumInventoryController extends Controller
{
    public function dashboard(Request $request)
    {
        $gaType = $request->get('ga_type', 'all');
        if (!in_array($gaType, ['all', 'Permintaan', 'Temuan'], true)) {
            $gaType = 'all';
        }

        $atkPending = Ticket::where('payload->request_type', 'atk_rtk')
            ->where(function ($query) {
                $query->whereNull('payload->workflow_status')
                    ->orWhereNotIn('payload->workflow_status', ['HANDED_OVER', 'CLOSED', 'CANCELLED', 'REJECTED_BY_MANAGER']);
            })
            ->count();
        $consumptionPending = Ticket::where('payload->request_type', 'consumption')
            ->where(function ($query) {
                $query->whereNull('payload->workflow_status')
                    ->orWhereNotIn('payload->workflow_status', ['CLOSED', 'CANCELLED', 'REJECTED_BY_MANAGER']);
            })
            ->count();
        $inventoryTablesReady = collect([
            'consumable_items',
            'procurement_receivings',
            'stock_opnames',
        ])->every(fn ($table) => Schema::hasTable($table));

        if ($inventoryTablesReady) {
            $lowStockCount = ConsumableItem::whereColumn('small_stock', '<=', 'minimum_stock')->where('is_active', true)->count();
            $pendingReceiving = ProcurementReceiving::whereIn('status', ['DRAFT', 'SUBMITTED', 'PO_CREATED', 'PO_SENT_TO_VENDOR', 'DELIVERY_SCHEDULED'])->count();
            $currentOpname = StockOpname::where('period', now()->format('Y-m'))->latest()->first();
            $lowStockItems = ConsumableItem::whereColumn('small_stock', '<=', 'minimum_stock')->where('is_active', true)->orderBy('name')->take(8)->get();
        } else {
            $lowStockCount = 0;
            $pendingReceiving = 0;
            $currentOpname = null;
            $lowStockItems = collect();
        }

        $gaBaseQuery = Ticket::with(['requester', 'status'])
            ->where('payload->request_type', 'ga_request_finding')
            ->when($gaType !== 'all', fn ($query) => $query->where('payload->report_type', $gaType));

        $gaTickets = (clone $gaBaseQuery)->latest()->get();
        $gaTotalAll = Ticket::where('payload->request_type', 'ga_request_finding')->count();
        $gaPermintaanAll = Ticket::where('payload->request_type', 'ga_request_finding')->where('payload->report_type', 'Permintaan')->count();
        $gaTemuanAll = Ticket::where('payload->request_type', 'ga_request_finding')->where('payload->report_type', 'Temuan')->count();

        $gaStats = [
            'total' => $gaTickets->count(),
            'open' => $gaTickets->filter(fn ($ticket) => ($ticket->status->name ?? null) === 'Open')->count(),
            'in_progress' => $gaTickets->filter(fn ($ticket) => in_array($ticket->status->name ?? null, ['In Progress', 'Pending'], true))->count(),
            'completed' => $gaTickets->filter(fn ($ticket) => in_array($ticket->status->name ?? null, ['Resolved', 'Closed'], true))->count(),
            'all_total' => $gaTotalAll,
            'all_permintaan' => $gaPermintaanAll,
            'all_temuan' => $gaTemuanAll,
        ];

        $gaStatusBreakdown = $gaTickets
            ->groupBy(fn ($ticket) => $ticket->status->name ?? 'Tanpa Status')
            ->map(fn ($items) => $items->count())
            ->sortDesc();

        $gaLocationBreakdown = $gaTickets
            ->groupBy(fn ($ticket) => data_get($ticket->payload, 'location') ?: 'Tanpa Lokasi')
            ->map(fn ($items) => $items->count())
            ->sortDesc()
            ->take(6);

        $gaRecentTickets = $gaTickets->take(8);

        return view('bum.dashboard', compact(
            'atkPending',
            'consumptionPending',
            'lowStockCount',
            'pendingReceiving',
            'currentOpname',
            'lowStockItems',
            'inventoryTablesReady',
            'gaType',
            'gaStats',
            'gaStatusBreakdown',
            'gaLocationBreakdown',
            'gaRecentTickets'
        ));
    }

    public function items(Request $request)
    {
        $sort = $request->get('sort', 'name');
        $direction = $request->get('direction') === 'desc' ? 'desc' : 'asc';
        $sortable = [
            'code' => 'code',
            'name' => 'name',
            'category' => 'category',
            'location' => 'location',
            'current_stock' => 'current_stock',
            'minimum_stock' => 'minimum_stock',
            'is_active' => 'is_active',
        ];
        $sortColumn = $sortable[$sort] ?? 'name';

        $items = ConsumableItem::query()
            ->when($request->category, fn ($query, $category) => $query->where('category', $category))
            ->when($request->status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($request->status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($request->search, fn ($query, $search) => $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->orderBy($sortColumn, $direction)
            ->orderBy('name')
            ->paginate(15);

        $uoms = ConsumableUom::where('is_active', true)->orderBy('sort_order')->orderBy('code')->get();

        return view('bum.items', compact('items', 'uoms'));
    }

    public function uoms(Request $request)
    {
        $uoms = ConsumableUom::query()
            ->when($request->search, fn ($query, $search) => $query->where(fn ($q) => $q->where('code', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")))
            ->orderBy('sort_order')
            ->orderBy('code')
            ->paginate(20);

        return view('bum.uoms', compact('uoms'));
    }

    public function storeUom(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:30|alpha_dash|unique:consumable_uoms,code',
            'name' => 'required|string|max:80',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $data['code'] = strtolower($data['code']);
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        $data['is_active'] = $request->boolean('is_active', true);

        ConsumableUom::create($data);

        return back()->with('success', 'UOM berhasil ditambahkan.');
    }

    public function updateUom(Request $request, ConsumableUom $uom)
    {
        $data = $request->validate([
            'code' => 'required|string|max:30|alpha_dash|unique:consumable_uoms,code,' . $uom->id,
            'name' => 'required|string|max:80',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $data['code'] = strtolower($data['code']);
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        $data['is_active'] = $request->boolean('is_active');

        $uom->update($data);

        return back()->with('success', 'UOM berhasil diperbarui.');
    }

    public function storeItem(Request $request, ConsumableStockService $stockService)
    {
        $data = $request->validate([
            'code' => 'required|string|max:50|unique:consumable_items,code',
            'name' => 'required|string|max:150',
            'category' => 'required|in:ATK,RTK',
            'large_uom' => 'required|exists:consumable_uoms,code',
            'small_uom' => 'required|exists:consumable_uoms,code',
            'conversion_qty' => 'required|integer|min:1',
            'unit_price' => 'nullable|numeric|min:0',
            'minimum_stock' => 'required|integer|min:0',
            'buffer_stock' => 'required|integer|min:0',
            'current_stock' => 'required|integer|min:0',
            'small_stock' => 'nullable|integer|min:0',
            'location' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $initialStock = (int) $data['current_stock'];
        $initialSmallStock = (int) ($data['small_stock'] ?? 0);
        $data['unit'] = $data['small_uom'];
        $data['current_stock'] = 0;
        $data['small_stock'] = 0;
        $data['is_active'] = $request->boolean('is_active', true);
        $item = ConsumableItem::create($data);

        if ($initialStock > 0) {
            $stockService->increase($item, $initialStock, 'initial_stock', $item->id, 'Stok awal Gudang Besar', auth()->id());
        }

        if ($initialSmallStock > 0) {
            $stockService->increaseSmall($item, $initialSmallStock, 'initial_stock', $item->id, 'Stok awal Gudang Kecil', auth()->id());
        }

        return redirect()
            ->route('bum.items', ['create' => 1])
            ->with('success', 'Master barang berhasil ditambahkan. Silakan input barang berikutnya jika ada.');
    }

    public function importItems(Request $request, ConsumableItemImportService $importService)
    {
        $data = $request->validateWithBag('itemImport', [
            'file' => 'required|file|mimes:xlsx|max:10240',
            'stock_mode' => 'required|in:keep,big,small,both',
        ]);

        try {
            $summary = $importService->import($data['file'], [
                'sheet_name' => ['Catalog Master', 'Catalog Master mini'],
                'stock_mode' => $data['stock_mode'],
            ], auth()->id());
        } catch (Throwable $exception) {
            return back()
                ->withErrors(['file' => $exception->getMessage()], 'itemImport')
                ->withInput();
        }

        $message = "Upload master selesai. Baru: {$summary['created']}, update: {$summary['updated']}, stok disesuaikan: {$summary['stock_adjusted']}, dilewati: {$summary['skipped']}.";
        if (!empty($summary['errors'])) {
            $message .= ' Catatan: ' . implode(' ', array_slice($summary['errors'], 0, 3));
        }

        return redirect()
            ->route('bum.items')
            ->with('success', $message);
    }

    public function downloadItemImportTemplate()
    {
        return response()->streamDownload(function () {
            $path = tempnam(sys_get_temp_dir(), 'master-barang-template-') . '.xlsx';
            ConsumableItemImportService::writeTemplateXlsx($path);
            readfile($path);
            @unlink($path);
        }, ConsumableItemImportService::templateFilename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function showItem(Request $request, ConsumableItem $item)
    {
        $item->loadCount('movements');
        $sort = $request->get('sort', 'created_at');
        $direction = $request->get('direction') === 'asc' ? 'asc' : 'desc';
        $sortable = [
            'created_at' => 'created_at',
            'movement_type' => 'movement_type',
            'qty' => 'qty',
            'balance_after' => 'balance_after',
        ];
        $sortColumn = $sortable[$sort] ?? 'created_at';

        $movements = StockMovement::with('creator')
            ->where('item_id', $item->id)
            ->orderBy($sortColumn, $direction)
            ->paginate(15);

        $receivingLines = ProcurementReceivingItem::with('receiving')
            ->where('item_id', $item->id)
            ->latest()
            ->take(10)
            ->get();

        $monthStart = now()->subMonths(5)->startOfMonth();
        $monthlyRows = StockMovement::query()
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as period")
            ->selectRaw("SUM(CASE WHEN balance_after > balance_before THEN qty ELSE 0 END) as incoming")
            ->selectRaw("SUM(CASE WHEN balance_after < balance_before THEN qty ELSE 0 END) as outgoing")
            ->where('item_id', $item->id)
            ->where('created_at', '>=', $monthStart)
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $monthlyTrend = collect(range(0, 5))->map(function ($index) use ($monthStart, $monthlyRows) {
            $period = $monthStart->copy()->addMonths($index)->format('Y-m');
            $row = $monthlyRows->get($period);

            return [
                'period' => $period,
                'incoming' => (int) ($row->incoming ?? 0),
                'outgoing' => (int) ($row->outgoing ?? 0),
            ];
        });

        $summary = [
            'incoming_total' => (int) StockMovement::where('item_id', $item->id)->whereColumn('balance_after', '>', 'balance_before')->sum('qty'),
            'outgoing_total' => (int) StockMovement::where('item_id', $item->id)->whereColumn('balance_after', '<', 'balance_before')->sum('qty'),
            'last_movement_at' => optional(StockMovement::where('item_id', $item->id)->latest()->first())->created_at,
            'stock_status' => $item->small_stock <= $item->minimum_stock ? 'LOW_STOCK_GUDANG_KECIL' : 'AMAN',
        ];

        $uoms = ConsumableUom::where('is_active', true)
            ->orWhereIn('code', [$item->large_uom, $item->small_uom])
            ->orderBy('sort_order')->orderBy('code')->get();

        return view('bum.item-show', compact('item', 'movements', 'receivingLines', 'monthlyTrend', 'summary', 'uoms'));
    }

    public function updateItem(Request $request, ConsumableItem $item)
    {
        $data = $request->validate([
            'code' => 'required|string|max:50|unique:consumable_items,code,' . $item->id,
            'name' => 'required|string|max:150',
            'category' => 'required|in:ATK,RTK',
            'large_uom' => 'required|exists:consumable_uoms,code',
            'small_uom' => 'required|exists:consumable_uoms,code',
            'conversion_qty' => 'required|integer|min:1',
            'unit_price' => 'nullable|numeric|min:0',
            'minimum_stock' => 'required|integer|min:0',
            'buffer_stock' => 'required|integer|min:0',
            'location' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $data['is_active'] = $request->boolean('is_active');
        $data['unit'] = $data['small_uom'];
        $item->update($data);

        return back()->with('success', 'Master barang berhasil diperbarui.');
    }

    public function updateItemCode(Request $request, ConsumableItem $item)
    {
        $data = $request->validateWithBag('itemCode', [
            'code' => 'required|string|max:50|unique:consumable_items,code,' . $item->id,
            'name' => 'required|string|max:150',
            'large_uom' => 'required|string|exists:consumable_uoms,code',
            'small_uom' => 'required|string|exists:consumable_uoms,code',
            'conversion_qty' => 'required|integer|min:1',
            'unit_price' => 'required|numeric|min:0|max:9999999999999.99|decimal:0,2',
            'location' => 'nullable|string|max:100',
        ]);

        $item->update([
            'code' => trim($data['code']),
            'name' => trim($data['name']),
            'large_uom' => $data['large_uom'],
            'small_uom' => $data['small_uom'],
            'unit' => $data['small_uom'],
            'conversion_qty' => $data['conversion_qty'],
            'unit_price' => $data['unit_price'],
            'location' => filled($data['location'] ?? null) ? trim($data['location']) : null,
        ]);

        return back()->with('success', 'Data barang berhasil diperbarui.');
    }

    public function updateItemStatus(Request $request, ConsumableItem $item)
    {
        $data = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        $isActive = (bool) $data['is_active'];
        $item->update(['is_active' => $isActive]);

        return back()->with(
            'success',
            $isActive
                ? 'Barang berhasil diaktifkan dan kembali tampil pada form permintaan user.'
                : 'Barang berhasil dinonaktifkan dan tidak lagi tampil pada form permintaan user.'
        );
    }

    public function adjustItemStock(Request $request, ConsumableItem $item, ConsumableStockService $stockService)
    {
        $data = $request->validate([
            'direction' => 'required|in:in,out',
            'stock_location' => 'required|in:big_warehouse,small_warehouse',
            'qty' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:500',
        ]);

        $locationLabel = $data['stock_location'] === 'small_warehouse' ? 'Gudang Kecil' : 'Gudang Besar';
        $notes = $data['notes'] ?: ($data['direction'] === 'in' ? "Penambahan stok manual {$locationLabel}" : "Pengurangan stok manual {$locationLabel}");

        try {
            if ($data['stock_location'] === 'small_warehouse' && $data['direction'] === 'in') {
                $stockService->increaseSmall($item, (int) $data['qty'], 'manual_adjustment', $item->id, $notes, auth()->id());
            } elseif ($data['stock_location'] === 'small_warehouse') {
                $stockService->decreaseSmall($item, (int) $data['qty'], 'manual_adjustment', $item->id, $notes, auth()->id());
            } elseif ($data['direction'] === 'in') {
                $stockService->increase($item, (int) $data['qty'], 'manual_adjustment', $item->id, $notes, auth()->id());
            } else {
                $stockService->decrease($item, (int) $data['qty'], 'manual_adjustment', $item->id, $notes, auth()->id());
            }
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage())->withInput();
        }

        return back()->with('success', 'Stok barang berhasil diperbarui.');
    }

    public function transfers(Request $request)
    {
        $filters = $request->validate([
            'item_id' => 'nullable|integer|exists:consumable_items,id',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'large_qty' => 'nullable|integer|min:1|max:2147483647',
            'return_ticket_id' => 'nullable|integer|exists:requests,id',
        ]);

        $returnTicket = $this->transferReturnTicket($filters['return_ticket_id'] ?? null);
        $items = ConsumableItem::orderBy('name')->get();
        $transfers = StockMovement::with(['item', 'creator', 'transferReceipt'])
            ->where('reference_type', 'warehouse_transfer')
            ->where('movement_type', 'TRANSFER_OUT')
            ->when($filters['item_id'] ?? null, fn ($query, $id) => $query->where('item_id', $id))
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('bum.transfers', compact('items', 'transfers', 'returnTicket'));
    }

    public function storeTransfer(Request $request, ConsumableStockService $stockService)
    {
        $isSingleItem = !$request->has('items');
        $itemRules = $isSingleItem ? [
            'item_id' => ['required', 'integer', Rule::exists('consumable_items', 'id')->where('is_active', true)],
            'large_qty' => 'required|integer|min:1|max:2147483647',
        ] : [
            'items' => 'required|array|min:1|max:100',
            'items.*.item_id' => ['required', 'integer', 'distinct', Rule::exists('consumable_items', 'id')->where('is_active', true)],
            'items.*.large_qty' => 'required|integer|min:1|max:2147483647',
        ];
        $data = $request->validate(array_merge($itemRules, [
            'notes' => 'nullable|string|max:500',
            'return_ticket_id' => 'nullable|integer|exists:requests,id',
        ]));

        $returnTicket = $this->transferReturnTicket($data['return_ticket_id'] ?? null);
        $rows = $isSingleItem ? [['item_id' => $data['item_id'], 'large_qty' => $data['large_qty']]] : $data['items'];

        $transfers = DB::transaction(function () use ($data, $rows, $isSingleItem, $stockService, $request, $returnTicket) {
            $transfers = collect();
            // Lock items in a consistent order when concurrent transfers overlap.
            foreach (collect($rows)->sortBy('item_id') as $index => $row) {
                $item = ConsumableItem::where('is_active', true)->lockForUpdate()->findOrFail($row['item_id']);
                try {
                    [$out, $in] = $stockService->transferBigToSmall(
                        $item,
                        (int) $row['large_qty'],
                        'warehouse_transfer',
                        null,
                        $data['notes'] ?? ($returnTicket ? 'Pengisian stok untuk '.$returnTicket->ticket_no : null),
                        $request->user()->id
                    );
                } catch (InvalidArgumentException $exception) {
                    $field = $isSingleItem ? 'large_qty' : 'items.'.$index.'.large_qty';
                    throw ValidationException::withMessages([$field => $item->name.': '.$exception->getMessage()]);
                }

                // Keep the outgoing and incoming history paired for each item.
                $out->update(['reference_id' => $out->id]);
                $in->update(['reference_id' => $out->id]);
                $transfers->push($out);
            }

            return $transfers;
        });

        $redirect = $returnTicket
            ? redirect()->route('ticket.show', $returnTicket)
            : redirect()->route('bum.transfers');

        return $redirect
            ->with('success', 'Transfer '.$transfers->count().' barang berhasil. Stok Gudang Besar dan Gudang Kecil serta histori setiap barang sudah diperbarui.');
    }

    public function stockCard(Request $request)
    {
        $sort = $request->get('sort', 'created_at');
        $direction = $request->get('direction') === 'asc' ? 'asc' : 'desc';
        $sortable = [
            'created_at' => 'created_at',
            'item_id' => 'item_id',
            'movement_type' => 'movement_type',
            'qty' => 'qty',
            'balance_before' => 'balance_before',
            'balance_after' => 'balance_after',
            'reference_type' => 'reference_type',
        ];
        $sortColumn = $sortable[$sort] ?? 'created_at';

        $items = ConsumableItem::orderBy('name')->get();
        $movements = StockMovement::with(['item', 'creator'])
            ->when($request->item_id, fn ($query, $itemId) => $query->where('item_id', $itemId))
            ->when($request->date_from, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($request->date_to, fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->orderBy($sortColumn, $direction)
            ->paginate(20);

        return view('bum.stock-card', compact('items', 'movements'));
    }

    public function receivings(ProcurementReceivingStockService $receivingStock)
    {
        $request = request();
        $sort = $request->get('sort', 'created_at');
        $direction = $request->get('direction') === 'asc' ? 'asc' : 'desc';
        $sortable = [
            'reference_number' => 'reference_number',
            'vendor_name' => 'vendor_name',
            'status' => 'status',
            'received_date' => 'received_date',
            'created_at' => 'created_at',
        ];
        $sortColumn = $sortable[$sort] ?? 'created_at';

        $baseQuery = ProcurementReceiving::query()
            ->when($request->status, fn ($query, $status) => $query->where('status', $status))
            ->when($request->date_from, fn ($query, $date) => $query->whereDate('received_date', '>=', $date))
            ->when($request->date_to, fn ($query, $date) => $query->whereDate('received_date', '<=', $date))
            ->when($request->search, function ($query, $search) {
                $query->where(function ($builder) use ($search) {
                    $builder->where('reference_number', 'like', "%{$search}%")
                        ->orWhere('vendor_name', 'like', "%{$search}%")
                        ->orWhere('po_number', 'like', "%{$search}%")
                        ->orWhere('do_number', 'like', "%{$search}%")
                        ->orWhere('gr_number', 'like', "%{$search}%")
                        ->orWhereHas('items.item', function ($itemQuery) use ($search) {
                            $itemQuery->where('code', 'like', "%{$search}%")
                                ->orWhere('name', 'like', "%{$search}%");
                        });
                });
            });

        $filteredIds = (clone $baseQuery)->select('id');
        $receivingLines = ProcurementReceivingItem::whereIn('receiving_id', $filteredIds);
        $receivingStats = [
            'documents' => (clone $baseQuery)->count(),
            'order_qty' => (clone $receivingLines)->sum('qty_ordered'),
            'received_qty' => (clone $receivingLines)->sum('qty_received'),
            'rejected_qty' => (clone $receivingLines)->sum('qty_rejected'),
        ];

        $receivings = $baseQuery
            ->withCount('items')
            ->withSum('items', 'qty_ordered')
            ->withSum('items', 'qty_received')
            ->withSum('items', 'qty_rejected')
            ->with('items:id,receiving_id,item_id,qty_received')
            ->orderBy($sortColumn, $direction)
            ->paginate(10);
        $posted = $receivingStock->postedQuantities($receivings->getCollection()->modelKeys());
        foreach ($receivings as $receiving) {
            $receiving->unposted_qty = $receiving->items->groupBy('item_id')->map(
                fn ($lines, $itemId) => max(0, (int) $lines->sum('qty_received') - $posted->get($receiving->id.':'.$itemId, 0))
            )->sum();
        }
        $items = ConsumableItem::where('is_active', true)->orderBy('name')->get();

        return view('bum.receivings', compact('receivings', 'items', 'receivingStats'));
    }

    public function showReceiving(Request $request, ProcurementReceiving $receiving, ProcurementReceivingStockService $receivingStock)
    {
        $receiving->load(['items' => fn ($query) => $query->orderBy('id')->with('item')]);
        $posted = $receivingStock->postedQuantities([$receiving->id]);
        $receiving->unposted_qty = $receiving->items->groupBy('item_id')->map(
            fn ($lines, $itemId) => max(0, (int) $lines->sum('qty_received') - $posted->get($receiving->id.':'.$itemId, 0))
        )->sum();
        $listFilters = $this->receivingListFilters($request);

        return view('bum.receiving-show', compact('receiving', 'listFilters'));
    }

    private function receivingListFilters(Request $request): array
    {
        $filters = $request->query('list', []);

        return is_array($filters) ? array_filter(
            \Illuminate\Support\Arr::only($filters, ['search', 'status', 'date_from', 'date_to', 'sort', 'direction', 'page']),
            fn ($value) => is_scalar($value)
        ) : [];
    }

    public function storeReceiving(Request $request, ProcurementReceivingStockService $receivingStock)
    {
        $data = $request->validate([
            'vendor_name' => 'nullable|string|max:150',
            'po_number' => 'nullable|string|max:80',
            'do_number' => 'nullable|string|max:80',
            'gr_number' => 'nullable|string|max:80',
            'scheduled_delivery_date' => 'nullable|date',
            'received_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => ['required', 'integer', 'distinct', Rule::exists('consumable_items', 'id')->where('is_active', true)],
            'items.*.qty_ordered' => 'required|integer|min:0|max:2147483647',
            'items.*.qty_received' => 'nullable|integer|min:0|max:2147483647',
            'items.*.qty_rejected' => 'nullable|integer|min:0|max:2147483647',
            'items.*.notes' => 'nullable|string',
        ]);

        $added = DB::transaction(function () use ($data, $receivingStock) {
            $hasReceived = collect($data['items'])->contains(fn ($row) => (int) ($row['qty_received'] ?? 0) > 0);
            $isPartial = collect($data['items'])->contains(fn ($row) => (int) ($row['qty_received'] ?? 0) + (int) ($row['qty_rejected'] ?? 0) < (int) $row['qty_ordered']);
            $receiving = ProcurementReceiving::create([
                'reference_number' => $this->nextReference('RCV'),
                'vendor_name' => $data['vendor_name'] ?? null,
                'po_number' => $data['po_number'] ?? null,
                'do_number' => $data['do_number'] ?? null,
                'gr_number' => $data['gr_number'] ?? null,
                'scheduled_delivery_date' => $data['scheduled_delivery_date'] ?? null,
                'received_date' => $data['received_date'] ?? ($hasReceived ? now()->toDateString() : null),
                'status' => $hasReceived ? ($isPartial ? 'PARTIALLY_RECEIVED' : 'RECEIVED') : 'SUBMITTED',
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($data['items'] as $row) {
                ProcurementReceivingItem::create([
                    'receiving_id' => $receiving->id,
                    'item_id' => $row['item_id'],
                    'qty_ordered' => $row['qty_ordered'],
                    'qty_received' => $row['qty_received'] ?? 0,
                    'qty_rejected' => $row['qty_rejected'] ?? 0,
                    'notes' => $row['notes'] ?? null,
                ]);
            }

            return $receivingStock->synchronize($receiving, auth()->id());
        }, 3);

        return redirect()
            ->route('bum.receivings', ['create' => 1])
            ->with('success', $added > 0
                ? 'Dokumen penerimaan berhasil dibuat dan jumlah Terima sudah masuk stok Gudang Besar di Master Barang.'
                : 'Dokumen penerimaan berhasil dibuat. Stok bertambah setelah jumlah Terima diisi.');
    }

    public function receive(Request $request, ProcurementReceiving $receiving, ProcurementReceivingStockService $receivingStock)
    {
        $completePayload = $request->has('items_payload');
        if ($completePayload) {
            $request->validate(['items_payload' => 'required|string|json|max:5242880']);
            $request->merge(['items' => json_decode($request->input('items_payload'), true, 512, JSON_THROW_ON_ERROR)]);
        }
        $data = $request->validate([
            'status' => 'required|in:RECEIVED,PARTIALLY_RECEIVED,REJECTED,STORED,CLOSED',
            'received_date' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.qty_received' => 'required|integer|min:0|max:2147483647',
            'items.*.qty_rejected' => 'required|integer|min:0|max:2147483647',
            'items.*.notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($data, $receiving, $receivingStock, $completePayload) {
            $receiving = ProcurementReceiving::whereKey($receiving->id)->lockForUpdate()->firstOrFail();
            $lines = $receiving->items()->orderBy('item_id')->orderBy('id')->lockForUpdate()->get();
            if (array_diff(array_keys($data['items']), $lines->modelKeys())
                || ($completePayload && count($data['items']) !== $lines->count())) {
                throw ValidationException::withMessages(['items' => 'Daftar barang tidak lengkap atau dokumen berubah. Muat ulang detail penerimaan sebelum menyimpan.']);
            }
            $receiving->update([
                'status' => $data['status'],
                'received_date' => $data['received_date'],
            ]);

            foreach ($lines as $line) {
                $row = $data['items'][$line->id] ?? null;
                if (!$row) {
                    continue;
                }

                $line->update([
                    'qty_received' => (int) $row['qty_received'],
                    'qty_rejected' => (int) $row['qty_rejected'],
                    'notes' => $row['notes'] ?? $line->notes,
                ]);
            }
            $receivingStock->synchronize($receiving, auth()->id());
        }, 3);

        return redirect()->route('bum.receivings.show', ['receiving' => $receiving, 'list' => $this->receivingListFilters($request)])
            ->with('success', 'Penerimaan diperbarui. Jumlah Terima sudah tercatat di stok Gudang Besar pada Master Barang.');
    }

    public function opnames()
    {
        $sort = request('sort', 'created_at');
        $direction = request('direction') === 'asc' ? 'asc' : 'desc';
        $sortable = [
            'period' => 'period',
            'status' => 'status',
            'created_at' => 'created_at',
        ];
        $sortColumn = $sortable[$sort] ?? 'created_at';

        $opnames = StockOpname::with('items.item')
            ->orderBy($sortColumn, $direction)
            ->paginate(12);
        $items = ConsumableItem::where('is_active', true)->orderBy('name')->get();

        return view('bum.opnames', compact('opnames', 'items'));
    }

    public function storeOpname(Request $request, ConsumableStockService $stockService)
    {
        $data = $request->validate([
            'period' => 'required|date_format:Y-m',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|exists:consumable_items,id',
            'items.*.stock_location' => 'required|in:big_warehouse,small_warehouse',
            'items.*.physical_stock' => 'required|integer|min:0',
            'items.*.notes' => 'nullable|string',
        ]);

        $opname = DB::transaction(function () use ($data, $stockService) {
            $opname = StockOpname::create([
                'period' => $data['period'],
                'status' => 'CLOSED',
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($data['items'] as $row) {
                $item = ConsumableItem::lockForUpdate()->findOrFail($row['item_id']);
                $stockLocation = $row['stock_location'];
                $isSmallWarehouse = $stockLocation === 'small_warehouse';
                $systemStock = (int) ($isSmallWarehouse ? $item->small_stock : $item->current_stock);
                $physicalStock = (int) $row['physical_stock'];
                $variance = $physicalStock - $systemStock;
                $locationLabel = $isSmallWarehouse ? 'Gudang Kecil' : 'Gudang Besar';

                $opname->items()->create([
                    'item_id' => $item->id,
                    'stock_location' => $stockLocation,
                    'system_stock' => $systemStock,
                    'physical_stock' => $physicalStock,
                    'variance' => $variance,
                    'notes' => $row['notes'] ?? null,
                ]);

                if ($variance !== 0) {
                    if ($isSmallWarehouse) {
                        $stockService->adjustmentSmall($item, $variance, 'stock_opname', $opname->id, "Adjustment stock opname {$locationLabel} {$data['period']}", auth()->id());
                    } else {
                        $stockService->adjustment($item, $variance, 'stock_opname', $opname->id, "Adjustment stock opname {$locationLabel} {$data['period']}", auth()->id());
                    }
                }
            }

            return $opname;
        });

        return redirect()
            ->route('bum.opnames')
            ->with('success', 'Stock opname selesai dan adjustment tercatat. Laporan hasil opname sudah dapat diunduh.')
            ->with('opname_report_id', $opname->id);
    }

    public function downloadOpnameReport(StockOpname $opname, StockOpnameReportService $reportService)
    {
        abort_unless($opname->status === 'CLOSED', 404, 'Laporan tersedia setelah stock opname selesai.');

        return response($reportService->make(new \Illuminate\Database\Eloquent\Collection([$opname]), $opname->period), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="stock-opname-'.$opname->period.'-'.$opname->id.'.pdf"',
        ]);
    }

    public function downloadOpnamePeriodReport(Request $request, StockOpnameReportService $reportService)
    {
        $data = $request->validate(['period' => 'required|date_format:Y-m']);
        $opnames = StockOpname::where('period', $data['period'])->where('status', 'CLOSED')->orderBy('id')->get();
        if ($opnames->isEmpty()) {
            return back()->with('error', 'Belum ada stock opname selesai pada periode '.$data['period'].'.');
        }

        return response($reportService->make($opnames, $data['period']), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rekap-stock-opname-'.$data['period'].'.pdf"',
        ]);
    }

    public function reports(Request $request)
    {
        $data = $request->validate(['period' => 'nullable|date_format:Y-m']);
        $period = $data['period'] ?? now()->format('Y-m');
        $date = Carbon::createFromFormat('!Y-m', $period);

        $opnameRows = StockOpname::with('items.item')
            ->where('period', $period)
            ->where('status', 'CLOSED')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()->flatMap(fn ($opname) => $opname->items->sortByDesc('id'))
            ->filter(fn ($row) => $row->item !== null)
            ->unique(fn ($row) => $row->item_id.':'.$row->stock_location)
            ->values();

        $usage = StockMovement::with('item')
            ->where('movement_type', 'OUT')
            ->where('stock_location', 'small_warehouse')
            ->whereYear('created_at', $date->year)
            ->whereMonth('created_at', $date->month)
            ->get()
            ->groupBy('item_id');

        $firstMovements = StockMovement::where('stock_location', 'small_warehouse')
            ->whereIn('item_id', $usage->keys())
            ->where('created_at', '>=', $date->copy()->startOfMonth())
            ->where('created_at', '<', $date->copy()->addMonth()->startOfMonth())
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('item_id');
        $usageChart = $usage->map(function ($rows, $itemId) use ($firstMovements) {
            $first = $firstMovements->get($itemId)?->first();
            return [
                'name' => $rows->first()->item?->name ?? 'Barang tidak tersedia',
                'code' => $rows->first()->item?->code ?? '-',
                'unit' => $first?->balance_uom ?: ($rows->first()->item?->small_uom ?? ''),
                'opening' => (int) ($first?->balance_before ?? 0),
                'outgoing' => (int) $rows->sum('qty'),
            ];
        })->sortByDesc('outgoing')->values();

        $receivings = ProcurementReceiving::with('items.item')
            ->whereYear('received_date', $date->year)
            ->whereMonth('received_date', $date->month)
            ->latest('received_date')
            ->get();

        $consumptions = Ticket::with(['approvals', 'histories', 'attachments'])->where('payload->request_type', 'consumption')
            ->whereYear('created_at', $date->year)
            ->whereMonth('created_at', $date->month)
            ->latest()
            ->get();

        $gaReports = Ticket::where('payload->request_type', 'ga_request_finding')
            ->whereYear('created_at', $date->year)
            ->whereMonth('created_at', $date->month)
            ->get();

        $consumptionSlaSummary = app(ConsumptionSlaService::class)->summarize($consumptions);
        $consumptionChart = $consumptions->groupBy(fn ($ticket) => trim((string) data_get($ticket->payload, 'consumption_type')) ?: 'Tidak diketahui')
            ->map(fn ($tickets, $name) => ['name' => $name, 'value' => $tickets->count()])
            ->sortByDesc('value')->values();
        $gaReportChart = $gaReports->groupBy(fn ($ticket) => trim((string) data_get($ticket->payload, 'report_type')) ?: 'Tidak diketahui')
            ->map(fn ($tickets, $name) => ['name' => $name, 'value' => $tickets->count()])
            ->sortByDesc('value')->values();

        return view('bum.reports', compact('period', 'usage', 'usageChart', 'opnameRows', 'receivings', 'consumptions', 'consumptionChart', 'gaReportChart', 'consumptionSlaSummary'));
    }

    private function transferReturnTicket(?int $id): ?Ticket
    {
        if (!$id) {
            return null;
        }

        $ticket = Ticket::findOrFail($id);
        abort_unless(data_get($ticket->payload, 'request_type') === 'atk_rtk' && TicketAccess::canView(auth()->user(), $ticket), 403);

        return $ticket;
    }

    private function nextReference(string $prefix): string
    {
        return $prefix . '-' . now()->format('Ymd-His');
    }
}
