<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Quotation;
use App\Support\PaymentDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationController extends CrudController
{
    protected string $model = Quotation::class;
    protected array $rules = [
        'customer_id' => 'required|string|exists:customers,customer_id',
        'customer_name' => 'nullable|string',
        'status' => 'nullable|string',
        'items' => 'required|array|min:1',
        'discount' => 'nullable|numeric|min:0',
        'tax' => 'nullable|numeric|min:0',
        'valid_until' => 'nullable|date_format:Y-m-d',
    ];

    protected function searchColumns(): array
    {
        return ['quotation_no', 'customer_id', 'customer_name', 'status'];
    }

    public function store(Request $r)
    {
        $data = $r->validate($this->rules);
        $this->rejectAcceptedInput($data);
        $data = $this->totals($data);
        return DB::transaction(function () use ($data) {
            $data['quotation_no'] = 'TMP-QTN-'.\Illuminate\Support\Str::uuid();
            $q = Quotation::create($data);
            $number = 'HFL-QTN-'.str_pad((string) $q->id, 6, '0', STR_PAD_LEFT);
            // Legacy numbers are never overwritten. Abort the entire creation
            // if a pre-existing record has already reserved the new number.
            if (Quotation::where('quotation_no', $number)->where('id', '<>', $q->id)->exists()) {
                throw ValidationException::withMessages(['quotation_no' => ['Quotation number collision; reconciliation required.']]);
            }
            $q->quotation_no = $number;
            $q->save();
            return $this->ok($q->fresh(), 'Created');
        }, 3);
    }

    public function update(Request $r, $id)
    {
        $rules = $this->rules;
        foreach ($rules as $field => $rule) {
            $rules[$field] = str_replace('required|', '', $rule);
        }
        $data = $r->validate($rules);
        $this->rejectAcceptedInput($data);

        return DB::transaction(function () use ($id, $data) {
            $q = Quotation::lockForUpdate()->findOrFail($id);
            if ($this->isAccepted($q->status) || $this->hasInvoice($q)) {
                return $this->fail('Accepted or linked quotation cannot be edited.', [], 409);
            }
            // Only an explicit financial edit recalculates amounts. Metadata-only
            // edits do not rewrite a legacy financial snapshot.
            if (array_intersect(['items', 'discount', 'tax'], array_keys($data))) {
                $data = $this->totals(array_replace([
                    'items' => $q->items,
                    'discount' => $q->discount,
                    'tax' => $q->tax,
                ], $data));
            }
            $q->update($data);
            return $this->ok($q->fresh(), 'Updated');
        }, 3);
    }

    private function isAccepted(mixed $status): bool
    {
        return strtolower(trim((string) $status)) === 'accepted';
    }

    private function rejectAcceptedInput(array $data): void
    {
        if ($this->isAccepted($data['status'] ?? null)) {
            throw ValidationException::withMessages(['status' => ['Use the quotation acceptance action.']]);
        }
    }

    private function hasInvoice(Quotation $q): bool
    {
        return Invoice::where('quotation_id', (string) $q->id)->exists();
    }

    public function accept($id)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            // Serialize requests accepting the same quotation. The invoice and
            // status change must commit together or both roll back.
            $q = Quotation::where('is_test', false)->lockForUpdate()->findOrFail($id);
            if (!\App\Models\Customer::where('customer_id', $q->customer_id)->exists()) {
                return $this->fail('Quotation has an invalid Customer ID. Please correct it before accepting.', ['customer_id' => ['Customer ID does not exist.']], 422);
            }

            // Existing links may predate this fix. Never create a second invoice
            // or silently repair ambiguous historical financial records.
            $linked = Invoice::where('quotation_id', (string) $q->id)
                ->orderBy('id')->limit(2)->get();
            if ($linked->isNotEmpty()) {
                $inv = $linked->first();
                if ($linked->count() !== 1 || $q->status !== 'Accepted'
                    || (bool) $inv->is_test
                    || (string) $inv->customer_id !== (string) $q->customer_id
                    || in_array(strtolower(trim((string) $inv->status)), ['void', 'voided', 'cancelled'], true)) {
                    return $this->fail('Quotation invoice link requires reconciliation.', [], 409);
                }

                return $this->ok(['quotation' => $q, 'invoice' => $inv], 'Quotation already accepted');
            }
            if ($this->isAccepted($q->status)) {
                return $this->fail('Accepted quotation has no linked invoice; reconciliation required.', [], 409);
            }

            // Do not silently repair historical quotes during conversion.
            try {
                $expected = $this->totals([
                    'items' => $q->items,
                    'discount' => $q->discount,
                    'tax' => $q->tax,
                ]);
            } catch (ValidationException $e) {
                return $this->fail('Quotation amounts require reconciliation.', [], 409);
            }
            foreach (['subtotal', 'discount', 'tax', 'grand_total'] as $field) {
                if (PaymentDecimal::units($q->$field) !== PaymentDecimal::units($expected[$field])) {
                    return $this->fail('Quotation totals require reconciliation.', [], 409);
                }
            }

            $inv = Invoice::create([
                'invoice_no' => 'TMP-INV-'.\Illuminate\Support\Str::uuid(),
                'quotation_id' => $q->id,
                'customer_id' => $q->customer_id,
                'customer_name' => $q->customer_name,
                'status' => 'Unpaid',
                'items' => $q->items ?? [],
                'subtotal' => $q->subtotal,
                'discount' => $q->discount,
                'tax' => $q->tax,
                'grand_total' => $q->grand_total,
                'paid_amount' => 0,
                'outstanding' => $q->grand_total,
            ]);
            // Match InvoiceController's existing ID-based numbering convention.
            $inv->invoice_no = 'HFL-INV-'.now()->format('Ymd').'-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT);
            $inv->save();
            $q->update(['status' => 'Accepted']);

            return $this->ok(['quotation' => $q, 'invoice' => $inv], 'Quotation accepted and invoice created');
        }, 3);
    }
    private function totals(array $data): array
    {
        $max = 999999999999999; // DECIMAL(15,4) in ten-thousandths.
        $items = $data['items'] ?? null;
        if (!is_array($items) || count($items) === 0) {
            throw ValidationException::withMessages(['items' => ['At least one item is required.']]);
        }
        $subtotal = 0;
        foreach ($items as $index => $item) {
            $units = is_array($item) ? PaymentDecimal::units($item['amount'] ?? null) : null;
            if ($units === null || $units > $max - $subtotal) {
                throw ValidationException::withMessages(['items' => ['Item amounts and subtotal must fit nonnegative DECIMAL(15,4).']]);
            }
            $subtotal += $units;
        }
        $discount = PaymentDecimal::units($data['discount'] ?? 0);
        $tax = PaymentDecimal::units($data['tax'] ?? 0);
        if ($discount === null || $tax === null) {
            throw ValidationException::withMessages(['amounts' => ['Discount and tax must fit nonnegative DECIMAL(15,4).']]);
        }
        // Preserve the existing amount-based discount clamp and tax semantics.
        $discount = min($subtotal, $discount);
        $net = $subtotal - $discount;
        if ($tax > $max - $net) {
            throw ValidationException::withMessages(['tax' => ['Grand total exceeds DECIMAL(15,4).']]);
        }
        $data['subtotal'] = PaymentDecimal::format($subtotal);
        $data['discount'] = PaymentDecimal::format($discount);
        $data['tax'] = PaymentDecimal::format($tax);
        $data['grand_total'] = PaymentDecimal::format($net + $tax);
        return $data;
    }
}
