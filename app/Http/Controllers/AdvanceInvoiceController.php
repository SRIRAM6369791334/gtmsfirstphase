<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DraftAccess;
use App\Models\AdvanceInvoice;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Services\ApplicationCollections;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdvanceInvoiceController extends Controller
{
    private const FIELDS = [
        'gstin', 'pan', 'consignee_address', 'consignee_gstin', 'consignee_district', 'consignee_state',
        'contact_person', 'contact_no', 'subject', 'reference_mineral', 'reference_details',
        'work_authorized_by', 'work_order_via', 'reference_staff', 'authorized_signatory_label',
        'bank_account_name', 'bank_account_number', 'bank_name_branch', 'bank_ifsc_code',
        'notes', 'seal_caption', 'payment_mode',
    ];

    private function context(string $module, int $application, bool $write = false): array
    {
        $modules = ApplicationCollections::modules();
        abort_unless(isset($modules[$module]), 404);
        [$class, $label, $key] = $modules[$module];
        $scope = $module === 'ec' ? 'ec_certificate' : $module;
        $canWrite = DraftAccess::canResume($scope);
        abort_unless($canWrite || (!$write && auth()->user()->can(($scope === 'lease' ? 'application' : $scope).'.view')), 403);
        $record = $class::findOrFail($application);
        $number = $record->$key ?: '#'.$application;
        $params = [$module, $application];
        $query = AdvanceInvoice::where('module', $module)->where('application_id', $application);
        return compact('record', 'params', 'label', 'number', 'query', 'canWrite');
    }

    public function history(string $module, int $application)
    {
        $ctx = $this->context($module, $application);
        return view('advance.history', $ctx + ['rows' => $ctx['query']->with('creator')->latest('id')->get(['id','invoice_no','invoice_date','grand_total','created_by'])]);
    }

    public function form(string $module, int $application, ?int $invoice = null)
    {
        $ctx = $this->context($module, $application, true);
        $record = $ctx['record'];
        $row = $invoice ? $ctx['query']->findOrFail($invoice) : null;
        if ($row) {
            abort_unless($row->created_by == auth()->id() || auth()->user()->can('temp_bill.edit'), 403);
        }
        if (!$row && !$this->payable($record)) {
            return redirect()->route('advance.history', $ctx['params'])->with('warning', 'Save a positive partial or full payment first.');
        }
        $c = $record->customer;
        $customers = Customer::with('district:id,name')->orderBy('customer_name')
            ->get(['id','customer_name','company_name','mobile_num','address','area','gstin','district_id']);
        $bankAccounts = BankAccount::where('is_active',true)->orderByDesc('is_default')->get();
        $b = $bankAccounts->first();
        $defaults = [
            'invoice_no' => 'ADV-'.today()->year.' • Assigned on save',
            'invoice_date' => today()->toDateString(), 'gst_mode' => 'off', 'gst_rate' => 0,
            'gstin' => '33AAQFG5164R1ZN', 'pan' => 'AAQFG5164R',
            'consignee_name' => $c?->company_name ?: $c?->customer_name,
            'consignee_address' => $c?->address ?: $c?->area, 'consignee_gstin' => $c?->gstin,
            'consignee_district' => $c?->district?->name, 'consignee_state' => 'Tamil Nadu',
            'contact_person' => $c?->customer_name, 'contact_no' => $c?->mobile_num,
            'subject' => $ctx['label'], 'reference_details' => $ctx['number'],
            'work_authorized_by' => "Dr.S.Karuppannan,\nManaging Partner,\nGeo Technical Mining Solutions.",
            'work_order_via' => 'Telephonic Discussion', 'authorized_signatory_label' => 'Authorised Signatory',
            'bank_account_name' => $b?->account_name, 'bank_account_number' => $b?->account_number,
            'bank_name_branch' => $b ? trim($b->bank_name.' / '.$b->branch_name, ' /') : '',
            'bank_ifsc_code' => $b?->ifsc_code,
        ];
        return view('advance.form', $ctx + compact('customers', 'bankAccounts', 'defaults', 'row') + [
            'tempTax' => $row?->document(false), 'submissionToken' => old('submission_token') ?: (string) Str::uuid(),
        ]);
    }

    private function payable($record): bool
    {
        return $record->paid_amount > 0 && in_array($record->payment_status, ['partial', 'paid'], true);
    }

    public function save(Request $request, string $module, int $application, ?int $invoice = null)
    {
        $ctx = $this->context($module, $application, true);
        $rules = array_fill_keys(self::FIELDS, 'nullable|string|max:3000');
        $data = $request->validate([
            ...$rules,
            'gstin' => ['nullable','regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'consignee_gstin' => ['nullable','regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'pan' => ['nullable','regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'contact_no' => ['nullable','regex:/^[6-9][0-9]{9}$/'],
            'bank_account_number' => ['nullable','regex:/^[0-9]{6,25}$/'],
            'bank_ifsc_code' => ['nullable','regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'submission_token' => $invoice ? 'prohibited' : 'required|uuid',
            'consignee_name' => 'required|string|min:2|max:255',
            'invoice_date' => 'required|date_format:Y-m-d',
            'gst_mode' => 'required|in:off,inclusive,exclusive',
            'gst_rate' => 'required|numeric|decimal:0,2|min:0|max:100',
            'items' => 'required|array|min:1|max:100',
            'items.*' => 'array:description_bullets,service_title,item_ref,sac_code,qty,amount',
            'items.*.description_bullets' => 'required|string|min:3|max:5000',
            'items.*.service_title' => 'nullable|string|max:255',
            'items.*.item_ref' => 'nullable|string|max:255',
            'items.*.qty' => 'required|numeric|decimal:0,2|min:0.01|max:99999999',
            'items.*.sac_code' => ['nullable','regex:/^[0-9]{4,8}$/'],
            'items.*.amount' => 'required|numeric|decimal:0,2|min:0.01|max:999999999.99',
            'seal_file' => 'nullable|image|mimes:png,jpg,jpeg|max:1024',
        ]);
        $totals = AdvanceInvoice::totals($data['items'], $data['gst_mode'], $data['gst_rate']);
        $row = DB::transaction(function () use ($ctx, $invoice, $module, $application, $request, $data, $totals) {
            $record = $ctx['record']->newQuery()->lockForUpdate()->findOrFail($application);
            if (!$invoice) {
                $existing = (clone $ctx['query'])->where('submission_token', $data['submission_token'])->first();
                if ($existing) {
                    return $existing;
                }
            }
            if (!$this->payable($record) || $totals['entered'] > round($record->paid_amount, 2)) {
                throw ValidationException::withMessages(['items' => 'The entered total cannot exceed the saved paid amount. Save the payment first.']);
            }
            $row = $invoice ? $ctx['query']->lockForUpdate()->findOrFail($invoice) : new AdvanceInvoice();
            if ($invoice) {
                abort_unless($row->created_by == auth()->id() || auth()->user()->can('temp_bill.edit'), 403);
            }
            if (!$invoice) {
                $row->module = $module;
                $row->application_id = $application;
                $row->created_by = auth()->id();
                $row->invoice_no = AdvanceInvoice::allocateNumber();
                $row->submission_token = $data['submission_token'];
            }
            $row->invoice_date = $data['invoice_date'];
            $row->grand_total = $totals['grand_total'];
            unset($data['seal_file'], $data['submission_token']);
            $row->details = $totals + $data + array_fill_keys(self::FIELDS, null);
            if ($request->boolean('remove_seal')) {
                $row->seal = null;
            }
            if ($file = $request->file('seal_file')) {
                $row->seal = 'data:'.$file->getMimeType().';base64,'.base64_encode($file->get());
            }
            $row->save();
            return $row;
        }, 3);
        return $request->input('after_save') === 'print'
            ? redirect()->route('advance.print', [...$ctx['params'], $row->id])
            : redirect()->route('advance.history', $ctx['params']);
    }

    public function print(string $module, int $application, int $invoice)
    {
        $ctx = $this->context($module, $application);
        $row = $ctx['query']->findOrFail($invoice);
        $ctx['canWrite'] = $ctx['canWrite'] && ($row->created_by == auth()->id() || auth()->user()->can('temp_bill.edit'));
        return view('advance.print', $ctx + [
            'tempTax' => $row->document(true), 'sealImageUrl' => $row->seal, 'activeType' => 'taxbill',
        ]);
    }

    public function destroy(string $module, int $application, int $invoice)
    {
        $ctx = $this->context($module, $application, true);
        $row = $ctx['query']->findOrFail($invoice);
        abort_unless($row->created_by == auth()->id() || auth()->user()->can('temp_bill.delete'), 403);
        $row->delete();
        return redirect()->route('advance.history', $ctx['params']);
    }
}
