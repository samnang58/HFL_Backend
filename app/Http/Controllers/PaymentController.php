<?php
namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Invoice;
use App\Models\Income;
use App\Models\Package;
use App\Models\TrackingEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentController extends CrudController {
    protected string $model=Payment::class;
    protected array $rules=[
        'invoice_id'=>'required|integer',
        'customer_id'=>'nullable|string',
        'amount'=>'required|numeric|gt:0',
        'method'=>'required|string',
        'reference'=>'nullable|string',
        'paid_at'=>'nullable|date',
        'idempotency_key'=>'required|string|max:100'
    ];
    protected function searchColumns():array{return ['payment_no','invoice_id','customer_id','reference','status'];}

    public function index(Request $r)
    {
        $q = Payment::query()->where('is_test', false);

        if ($r->filled('search')) {
            $s = $r->string('search');
            $q->where(function ($x) use ($s) {
                foreach ($this->searchColumns() as $c) {
                    $x->orWhere($c, 'like', '%' . $s . '%');
                }
            });
        }

        return $this->ok($q->latest()->paginate(\App\Support\BoundedPagination::perPage($r, 25)));
    }

    public function show($id)
    {
        return $this->ok(Payment::where('is_test', false)->findOrFail($id));
    }

    public function store(Request $r){
        $d=$r->validate($this->rules);
        $units = \App\Support\PaymentDecimal::units($d['amount']);
        if ($units === null || $units === 0) {
            return $this->fail('Payment amount must be positive and representable to four decimal places.', ['amount' => ['Invalid payment precision or range.']], 422);
        }
        $d['amount'] = \App\Support\PaymentDecimal::format($units);
        try {
            return DB::transaction(function()use($d, $units){
                // Lock the invoice before reading the key so retries for this
                // invoice see the payment committed by the preceding request.
                $inv=Invoice::where('is_test', false)->lockForUpdate()->findOrFail($d['invoice_id']);
                $existing = Payment::where('idempotency_key', $d['idempotency_key'])->first();
                if ($existing) {
                    return $this->replayPayment($existing, $inv, $d);
                }
                if (in_array(strtolower(trim((string) $inv->status)), ['cancelled', 'void', 'voided'], true)) {
                    return $this->fail('Payment cannot be recorded against a cancelled or void invoice.', [], 422);
                }
                // Read persisted decimals before model casts or arithmetic.
                $out = \App\Support\PaymentDecimal::units($inv->getRawOriginal('outstanding'));
                $paid = \App\Support\PaymentDecimal::units($inv->getRawOriginal('paid_amount'));
                $total = \App\Support\PaymentDecimal::units($inv->getRawOriginal('grand_total'));
                if ($out === null || $paid === null || $total === null || $paid > $total || $total - $paid !== $out) {
                    return $this->fail('Invoice balances require reconciliation before payment.', [], 422);
                }
                if ($out === 0) {
                    return $this->fail('Invoice is already fully paid.', [], 422);
                }
                if (!empty($d['customer_id']) && (string) $d['customer_id'] !== (string) $inv->customer_id) {
                    return $this->fail('Customer does not match the invoice.', ['customer_id' => ['Customer mismatch.']], 422);
                }
                $d['customer_id'] = $inv->customer_id;
                $amount = $d['amount'];
                if ($units > $out) {
                    return $this->fail('Payment exceeds outstanding balance', ['amount' => ['Maximum payment is '.\App\Support\PaymentDecimal::format($out)]], 422);
                }
                $newPaid = $paid + $units;
                $newOutstanding = $out - $units;
                $fullyPaid = $newOutstanding === 0;
                // Validate all linked package IDs before posting financial records.
                $items = is_array($inv->items) ? $inv->items : [];
                $packageIds = [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        return $this->fail('Invalid invoice item.', [], 422);
                    }
                    $packageId = $item['package_id'] ?? null;
                    if ($packageId === null || $packageId === '') {
                        continue; // Non-package invoice line.
                    }
                    if ((!is_int($packageId) && !is_string($packageId)) ||
                        preg_match('/^[1-9][0-9]*$/D', (string) $packageId) !== 1 ||
                        strlen((string) $packageId) > 20) {
                        return $this->fail('Invalid invoice package reference.', [], 422);
                    }
                    $packageIds[] = (string) $packageId;
                }
                $packageIds = array_values(array_unique($packageIds, SORT_STRING));
                $packages = collect();
                if ($packageIds !== []) {
                    $packages = Package::query()->whereIn('id', $packageIds)
                        ->orderBy('id')->lockForUpdate()->get();
                    if ($packages->count() !== count($packageIds)) {
                        return $this->fail('Invoice package reference requires reconciliation.', [], 422);
                    }
                    foreach ($packages as $pkg) {
                        if (!in_array((string) $pkg->id, $packageIds, true) ||
                            (string) $pkg->customer_id === '' ||
                            (string) $pkg->customer_id !== (string) $inv->customer_id) {
                            return $this->fail('Invoice package ownership requires reconciliation.', [], 422);
                        }
                    }
                }

                $d['payment_no']='TMP-PAY-'.(string) Str::uuid();
                $d['receipt_no']='TMP-RCP-'.(string) Str::uuid();
                $d['status']='Confirmed';
                $d['paid_at']=$d['paid_at']??now();
                $p=Payment::create($d);
                $p->payment_no='HFL-PAY-'.str_pad((string)$p->id,6,'0',STR_PAD_LEFT);
                $p->receipt_no='HFL-RCP-'.str_pad((string)$p->id,6,'0',STR_PAD_LEFT);
                $p->save();
                $inv->paid_amount = \App\Support\PaymentDecimal::format($newPaid);
                $inv->outstanding = \App\Support\PaymentDecimal::format($newOutstanding);
                $inv->status = $fullyPaid ? 'Paid' : 'Partially Paid';
                $inv->save();

                $in=Income::create([
                    'income_no'=>'TMP-INC-'.(string) Str::uuid(),
                    'payment_id'=>$p->id,'customer_id'=>$inv->customer_id,'invoice_id'=>$inv->id,'amount'=>$amount,
                    'category'=>'Invoice Payment','description'=>'Payment for '.$inv->invoice_no,'received_at'=>$d['paid_at']
                ]);
                $in->income_no='HFL-INC-'.str_pad((string)$in->id,6,'0',STR_PAD_LEFT);
                $in->save();

                $eligibleStatuses=['Invoiced','Partially Paid'];

                foreach($packages as $pkg){
                    if(!in_array((string)$pkg->status,$eligibleStatuses,true)) {
                        continue;
                    }

                    $nextStatus=$fullyPaid?'Ready for Delivery':'Partially Paid';

                    if((string)$pkg->status === $nextStatus) {
                        continue;
                    }

                    $pkg->status=$nextStatus;
                    $pkg->save();

                    TrackingEvent::create([
                        'tracking_number'=>$pkg->tracking_number,
                        'package_id'=>$pkg->id,
                        'status'=>$nextStatus,
                        'location'=>$pkg->warehouse_location ?: $pkg->to_warehouse ?: 'Cambodia',
                        'warehouse'=>'Cambodia Warehouse',
                        'staff_name'=>auth()->user()?->name ?? 'Finance',
                        'note'=>$fullyPaid
                            ? 'Invoice fully paid; package ready for delivery'
                            : 'Partial payment received',
                        'event_at'=>now()
                    ]);
                }

                return $this->ok(['payment'=>$p,'invoice'=>$inv,'income'=>$in],'Payment confirmed');
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Different invoices can race for the same globally unique key.
            // The failed transaction is rolled back before this lookup.
            $existing = Payment::where('idempotency_key', $d['idempotency_key'])->first();
            if (!$existing) {
                throw $e;
            }
            $inv = Invoice::where('is_test', false)->findOrFail($d['invoice_id']);
            return $this->replayPayment($existing, $inv, $d);
        }
    }

    private function replayPayment(Payment $payment, Invoice $invoice, array $request)
    {
        // Keep the legacy successful replay response shape. Never return a
        // test payment or an existing payment belonging to another request.
        $matches = !(bool) $payment->is_test
            && (string) $payment->idempotency_key === (string) $request['idempotency_key']
            && (string) $payment->invoice_id === (string) $invoice->id
            && (string) $payment->customer_id === (string) $invoice->customer_id
            && \App\Support\PaymentDecimal::units($payment->getRawOriginal('amount')) === \App\Support\PaymentDecimal::units($request['amount'])
            && (string) $payment->method === (string) $request['method']
            && (string) ($payment->reference ?? '') === (string) ($request['reference'] ?? '')
            && (!isset($request['customer_id']) || (string) $request['customer_id'] === (string) $payment->customer_id);

        if ($matches && isset($request['paid_at'])) {
            try {
                $matches = \Illuminate\Support\Carbon::parse($payment->paid_at)
                    ->equalTo(\Illuminate\Support\Carbon::parse($request['paid_at']));
            } catch (\Exception) {
                $matches = false;
            }
        }

        if (!$matches) {
            return $this->fail('Payment idempotency key conflicts with an existing request.', [], 409);
        }
        return $this->ok($payment, 'Payment already processed');
    }
}
