<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\PaymentDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class DataExportController extends Controller
{
    private const LIMIT = 5000; // Combined source rows; never silently truncate.
    // Only these explicitly approved scalar fields may leave the database.
    private const SOURCES = [
        'containers' => ['Containers', 'actual_arrival', ['id','container_number','container_type','shipping_mode','origin','destination','status','departure_date','estimated_arrival','actual_arrival','shipment_id'], []],
        'shipments' => ['Shipments', 'actual_arrival', ['id','shipment_number','shipping_mode','origin','destination','container_number','departure_date','eta','actual_arrival','status'], []],
        'packages' => ['Packages', 'created_at', ['id','package_id','tracking_number','customer_id','product_name','quantity','shipping_mode','status','shipping_date','total_cbm','total_weight','created_at'], ['total_cbm','total_weight']],
        'customers' => ['Customers', 'registration_date', ['id','customer_id','customer_code','username','full_name','company_name','phone','telegram','email','address','province','customer_group','sales_owner','sales_owner_id','status','registration_date'], []],
        'income' => ['Income', 'received_at', ['id','income_no','payment_id','invoice_id','customer_id','amount','category','description','received_at'], ['amount']],
        'expenses' => ['Expenses', 'expense_date', ['id','expense_no','expense_type','category','description','vendor','amount','currency','status','expense_date','paid_at','container_id','shipment_id','package_id','delivery_id'], ['amount']],
        'invoices' => ['Invoices', 'created_at', ['id','invoice_no','customer_id','status','grand_total','paid_amount','outstanding','due_date','created_at'], ['grand_total','paid_amount','outstanding']],
        'payments' => ['Payments', 'paid_at', ['id','payment_no','invoice_id','customer_id','amount','method','status','paid_at'], ['amount']],
    ];

    public function __invoke(Request $request)
    {
        $staff = $request->user();
        abort_unless($staff instanceof User && $staff->is_active && $staff->role === 'Super Admin', 403);
        $data = $request->validate([
            'categories' => 'required|array|min:1|max:8',
            'categories.*' => ['required','string','distinct',Rule::in(array_keys(self::SOURCES))],
            'mode' => 'required|in:summary,details,both',
            'period' => 'required|in:all,custom',
            'from' => 'required_if:period,custom|prohibited_if:period,all|date_format:Y-m-d',
            'to' => 'required_if:period,custom|prohibited_if:period,all|date_format:Y-m-d|after_or_equal:from',
        ]);
        $key = 'hfl:data-export:staff:'.$staff->getKey();
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::hit($key, 60) > 5) {
            return response()->json(['message'=>'Too many exports. Try again shortly.'],429,
                ['Retry-After'=>(string)max(1,RateLimiter::availableIn($key)), 'Cache-Control'=>'private, no-store']);
        }
        $book = new Spreadsheet();
        $temp = null;
        $counts = [];
        $summary = [
            ['Metric','Value','Basis / unit'],
            ['Period', $data['period'] === 'all' ? 'All time' : $data['from'].' to '.$data['to'], 'Inclusive dates; stored database dates'],
            ['Generated at', now('Asia/Phnom_Penh')->format('Y-m-d H:i:s'), 'Asia/Phnom_Penh'],
            ['Scope', 'Current HFL records', 'No ERPNext archive; no historical balance reconstruction'],
            ['Finance', 'Separate ledgers', 'Payments are not added to income; income/payment/invoice have no currency column'],
            ['Expense basis', 'expense_date', 'Current Paid/Pending/Cancelled status, not cash flow; paid_at shown in detail'],
            ['Container costs', 'Explicit expense.container_id link', 'Only selected expense rows, not inferred or allocated costs'],
            ['Test data', 'Known test markers excluded', 'Finance is_test and customer HFLTEST prefix; no universal marker for all tables'],
            ['Precision', '4 decimal places', 'Large totals beyond 15 significant digits are stored as exact text'],
        ];
        try {
            $total = 0;
            // Summary and detail are computed from the same retrieved rows.
            // No cross-ledger joins or payment/income double counting.
            foreach (self::SOURCES as $category => [$title,$date,$fields,$money]) {
                if (!in_array($category, $data['categories'], true)) continue;
                $table = $category === 'income' ? 'incomes' : $category;
                $q = DB::table($table)->select($fields);
                if (in_array($category,['income','invoices','payments'],true)) $q->where('is_test',false);
                if (in_array($category,['customers','packages'],true)) {
                    $q->where(fn($x) => $x->whereNull('customer_id')->orWhere('customer_id','not like','HFLTEST%'));
                }
                if ($data['period'] === 'custom') {
                    $q->whereDate($date,'>=',$data['from'])->whereDate($date,'<=',$data['to']);
                }
                $rows = $q->orderBy('id')->limit(self::LIMIT - $total + 1)->get();
                $total += $rows->count();
                if ($total > self::LIMIT) {
                    return response()->json(['message'=>'Export exceeds 5000 combined records. Select fewer categories or a shorter date range. No partial workbook created.'],422,['Cache-Control'=>'private, no-store']);
                }
                $counts[$category] = $rows->count();
                $summary[] = [$title.' records', $rows->count(), $data['period']==='all' ? 'All stored records in scope' : $date];
                $sums = [];
                if ($category === 'income') $sums['Recorded income (currency not recorded)'] = 0;
                if ($category === 'payments') $sums['Confirmed payments (separate ledger)'] = 0;
                if ($category === 'invoices') {
                    $sums['Billed invoice total'] = 0;
                    $sums['Current outstanding for selected invoices'] = 0;
                }
                if ($category === 'packages') {
                    $sums['Package weight (KG)'] = 0;
                    $sums['Package volume (CBM)'] = 0;
                }
                $arrivals = 0;
                $sheet = null;
                if ($data['mode'] !== 'summary') {
                    $sheet = $book->createSheet()->setTitle($title);
                    $this->writeRow($sheet,1,array_map(fn($s)=>ucwords(str_replace('_',' ',$s)), $fields));
                }
                foreach ($rows as $i => $row) {
                    if ($category === 'containers' && $row->actual_arrival !== null && $row->actual_arrival !== '') $arrivals++;
                    if ($category === 'income') $this->add($sums,'Recorded income (currency not recorded)',$row->amount);
                    if ($category === 'payments' && $row->status === 'Confirmed') $this->add($sums,'Confirmed payments (separate ledger)',$row->amount);
                    if ($category === 'invoices' && $row->status !== null && !in_array(strtolower(trim($row->status)),['draft','cancelled','void'],true)) {
                        $this->add($sums,'Billed invoice total',$row->grand_total);
                        $this->add($sums,'Current outstanding for selected invoices',$row->outstanding);
                    }
                    if ($category === 'packages') {
                        $this->add($sums,'Package weight (KG)',$row->total_weight);
                        $this->add($sums,'Package volume (CBM)',$row->total_cbm);
                    }
                    if ($category === 'expenses') {
                        $currency = strtoupper(trim((string)$row->currency)) ?: 'UNSPECIFIED';
                        $status = in_array($row->status,['Paid','Pending','Cancelled'],true) ? $row->status : 'Other';
                        $this->add($sums,$status.' expenses ('.$currency.')',$row->amount);
                        if (in_array($status,['Paid','Pending'],true)) {
                            $this->add($sums,'Total non-cancelled expenses ('.$currency.')',$row->amount);
                            if ($row->container_id !== null) $this->add($sums,$status.' container-linked expenses ('.$currency.')',$row->amount);
                        }
                    }
                    if ($sheet) {
                        $values = [];
                        foreach ($fields as $field) {
                            $values[] = in_array($field,$money,true) ? ['units'=>$this->units($row->$field)] : (string)($row->$field ?? '');
                        }
                        $this->writeRow($sheet,$i+2,$values);
                    }
                }
                if ($category === 'containers') $summary[] = ['Arrived containers',$arrivals,'Nonempty actual_arrival in selected scope'];
                foreach ($sums as $metric=>$units) $summary[] = [$metric,['units'=>$units],$category === 'expenses' ? 'expense_date; current status; no FX conversion' : 'Selected records; see scope'];
                if ($sheet) $this->style($sheet,count($fields),$rows->count()+1);
            }
            if ($data['mode'] !== 'details') {
                $sheet = $book->getSheet(0)->setTitle('Summary');
                foreach ($summary as $i=>$row) $this->writeRow($sheet,$i+1,$row);
                $this->style($sheet,3,count($summary));
                $sheet->getColumnDimension('A')->setWidth(54);
                $sheet->getColumnDimension('C')->setWidth(78);
            } else {
                $book->removeSheetByIndex(0);
            }
            $book->setActiveSheetIndex(0);
            $temp = tempnam(sys_get_temp_dir(),'hfl-data-');
            if ($temp === false || !chmod($temp,0600)) throw new \RuntimeException('Unable to secure export file.');
            (new Xlsx($book))->save($temp);
            if (filesize($temp) > 8*1024*1024) return response()->json(['message'=>'Workbook exceeds 8 MiB. Narrow your selection.'],422,['Cache-Control'=>'private, no-store']);
            $bytes = file_get_contents($temp);
            if ($bytes === false || $bytes === '') throw new \RuntimeException('Unable to read workbook.');
            // Mandatory metadata-only audit on successful generation; no row data or secrets.
            AuditLog::create([
                'user_id'=>$staff->id,'user_name'=>$staff->name,'action'=>'DATA EXPORT',
                'method'=>'GET','route'=>$request->path(),'entity_type'=>'data-export',
                'entity_id'=>null,'status'=>'success','response_code'=>200,
                'ip_address'=>$request->ip(),'user_agent'=>substr((string)$request->userAgent(),0,1000),
                'metadata'=>['categories'=>array_keys($counts),'counts'=>$counts,'period'=>$data['period'],
                    'from'=>$data['from']??null,'to'=>$data['to']??null,'mode'=>$data['mode']],
            ]);
            return response()->json(['success'=>true,'data'=>[
                'filename'=>'HFL_Data_Report_'.now('Asia/Phnom_Penh')->format('Y-m-d').'.xlsx',
                'count'=>$total,'base64'=>base64_encode($bytes),
            ]],200,['Cache-Control'=>'private, no-store','Pragma'=>'no-cache']);
        } catch (\UnexpectedValueException $e) {
            return response()->json(['message'=>'A selected record contains an unsupported decimal value. No partial workbook created.'],422,['Cache-Control'=>'private, no-store']);
        } finally {
            $book->disconnectWorksheets();
            if (is_string($temp) && is_file($temp)) unlink($temp);
        }
    }

    private function units(mixed $value): int
    {
        if ($value === null || $value === '') throw new \UnexpectedValueException('Missing decimal.');
        $negative = str_starts_with((string)$value,'-');
        $magnitude = $negative ? (is_float($value) || is_int($value) ? abs($value) : substr($value,1)) : $value;
        $units = PaymentDecimal::units($magnitude);
        if ($units === null) throw new \UnexpectedValueException('Invalid decimal.');
        return $negative ? -$units : $units;
    }

    private function add(array &$sums,string $metric,mixed $value): void
    {
        // 5000 * DECIMAL(15,4) maximum is below PHP_INT_MAX on 64-bit.
        $sums[$metric] = ($sums[$metric]??0) + $this->units($value);
    }

    private function writeRow(Worksheet $sheet,int $row,array $values): void
    {
        foreach ($values as $i=>$value) {
            $cell = Coordinate::stringFromColumnIndex($i+1).$row;
            if (is_array($value)) {
                $u = $value['units'];
                $a = abs($u);
                $text = ($u<0?'-':'').intdiv($a,10000).'.'.str_pad((string)($a%10000),4,'0',STR_PAD_LEFT);
                if ($a <= 999999999999999) {
                    $sheet->setCellValueExplicit($cell,(float)$text,DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('#,##0.0000');
                } else $sheet->setCellValueExplicit($cell,$text,DataType::TYPE_STRING);
            } elseif (is_int($value)) $sheet->setCellValueExplicit($cell,$value,DataType::TYPE_NUMERIC);
            else $sheet->setCellValueExplicit($cell,(string)$value,DataType::TYPE_STRING);
        }
    }

    private function style(Worksheet $sheet,int $columns,int $rows): void
    {
        $last = Coordinate::stringFromColumnIndex($columns);
        $sheet->getStyle('A1:'.$last.'1')->applyFromArray([
            'font'=>['bold'=>true,'color'=>['rgb'=>'FFFFFF']],
            'fill'=>['fillType'=>'solid','startColor'=>['rgb'=>'166534']],
        ]);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.$last.$rows);
        for ($i=1;$i<=$columns;$i++) $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth(23);
    }
}
