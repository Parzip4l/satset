<div class="item-row" data-item-row data-index="{{ $index }}">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div class="fw-bold text-dark small">Detail barang</div>
        <button type="button" class="btn btn-sm btn-light border" data-remove-item>Hapus</button>
    </div>
    <div class="row g-3">
        <div class="col-12">
            <label class="form-label" for="receiving-item-{{ $index }}">Barang</label>
            <select id="receiving-item-{{ $index }}" {{ $isTemplate ? 'data-name' : 'name' }}="items[{{ $index }}][item_id]" class="form-select item-select" required>
                <option></option>
                @foreach($items as $item)
                    <option value="{{ $item->id }}" @selected(($row['item_id'] ?? null) == $item->id)>{{ $item->code }} - {{ $item->name }} ({{ $item->large_uom }})</option>
                @endforeach
            </select>
        </div>
        @foreach(['qty_ordered' => 'Order', 'qty_received' => 'Terima', 'qty_rejected' => 'Tolak'] as $field => $label)
            <div class="col-md-4">
                <label class="form-label" for="receiving-{{ $field }}-{{ $index }}">{{ $label }}</label>
                <input id="receiving-{{ $field }}-{{ $index }}" type="number" min="0" step="1"
                    {{ $isTemplate ? 'data-name' : 'name' }}="items[{{ $index }}][{{ $field }}]"
                    class="form-control" value="{{ $row[$field] ?? ($field === 'qty_ordered' ? '' : 0) }}" @required($field === 'qty_ordered')>
            </div>
        @endforeach
        <div class="col-12">
            <label class="form-label" for="receiving-notes-{{ $index }}">Catatan Item</label>
            <input id="receiving-notes-{{ $index }}" {{ $isTemplate ? 'data-name' : 'name' }}="items[{{ $index }}][notes]" class="form-control" value="{{ $row['notes'] ?? '' }}">
        </div>
    </div>
</div>
