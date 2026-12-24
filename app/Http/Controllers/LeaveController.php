<?php

namespace App\Http\Controllers;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\LeaveService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B13.2 — Leave management pages. Rules live in LeaveService (K-4);
 *  route-bound requests resolve through tenant scopes (foreign = 404). */
class LeaveController extends Controller
{
    public function __construct(private readonly LeaveService $service) {}

    /** GET /hr/leaves */
    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), LeaveRequest::STATUSES, true) ? $request->query('status') : null;
        $staffId = $request->integer('staff_id') ?: null;
        $typeId = $request->integer('leave_type_id') ?: null;
        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));
        $balanceStaffId = $request->integer('balance_staff_id') ?: null;
        $year = (int) ($request->integer('year') ?: now()->year);

        $requests = LeaveRequest::query()
            ->with(['staff:id,code,name', 'leaveType:id,name,is_paid', 'approvedBy:id,name', 'createdBy:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($staffId, fn ($q) => $q->where('staff_id', $staffId))
            ->when($typeId, fn ($q) => $q->where('leave_type_id', $typeId))
            ->when($from && $to, fn ($q) => $q->overlapping($from, $to))
            ->orderByDesc('starts_at')->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (LeaveRequest $r) => [
                'id' => $r->id,
                'staff_id' => $r->staff_id,
                'staff' => $r->staff?->name,
                'staff_code' => $r->staff?->code,
                'type' => $r->leaveType?->name,
                'is_paid' => $r->leaveType?->is_paid,
                'starts_at' => $r->starts_at->toDateString(),
                'ends_at' => $r->ends_at->toDateString(),
                'days_count' => (float) $r->days_count,
                'reason' => $r->reason,
                'status' => $r->status,
                'approved_by' => $r->approvedBy?->name,
                'rejection_reason' => $r->rejection_reason,
                'cancel_reason' => $r->cancel_reason,
                'has_attachment' => $r->hasAttachment(),
                'attachment_name' => $r->attachment_name,
                'own' => $r->staff?->user_id === $request->user()->id,
                'created_at' => $r->created_at->toIso8601String(),
            ]);

        $balanceStaff = $balanceStaffId ? Staff::query()->find($balanceStaffId) : null;
        $balances = $balanceStaff ? $this->service->balanceSheet($balanceStaff, $year) : [];

        return Inertia::render('HR/Leaves/Index', [
            'requests' => $requests,
            'filters' => [
                'status' => $status, 'staff_id' => $staffId, 'leave_type_id' => $typeId,
                'from' => $from, 'to' => $to,
            ],
            'staff' => Staff::query()->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'leaveTypes' => LeaveType::query()->forBranch(TenantContext::branchId())->where('active', true)
                ->orderBy('name')->get(['id', 'code', 'name', 'is_paid', 'annual_entitlement_days', 'max_consecutive_days', 'requires_document', 'requires_approval', 'gender_id']),
            'balanceStaffId' => $balanceStaff?->id,
            'balanceYear' => $year,
            'balances' => $balances,
            'myStaffId' => Staff::query()->where('user_id', $request->user()->id)->value('id'),
            'stats' => [
                'pending' => $requests->where('status', 'pending')->count(),
                'approved' => $requests->where('status', 'approved')->count(),
                'rejected' => $requests->where('status', 'rejected')->count(),
            ],
        ]);
    }

    /** POST /hr/leaves */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'staff_id' => 'required|integer',
            'leave_type_id' => 'required|integer',
            'starts_at' => 'required|date',
            'ends_at' => 'required|date',
            'reason' => 'required|string|max:500',
            'document' => 'nullable|file|max:10240',
        ]);

        $leave = $this->service->submit($data, $request->file('document'), $request->user());

        return back()->with('success', $leave->isApproved()
            ? 'Leave recorded and auto-approved.'
            : 'Leave request submitted for approval.');
    }

    /** POST /hr/leaves/{leaveRequest}/approve */
    public function approve(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->service->approve($leaveRequest, $request->user());

        return back()->with('success', 'Leave approved.');
    }

    /** POST /hr/leaves/{leaveRequest}/reject */
    public function reject(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $data = $request->validate(['rejection_reason' => 'required|string|max:500']);
        $this->service->reject($leaveRequest, $data['rejection_reason'], $request->user());

        return back()->with('success', 'Leave rejected.');
    }

    /** POST /hr/leaves/{leaveRequest}/cancel */
    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $data = $request->validate(['cancel_reason' => 'required|string|max:500']);
        $this->service->cancel($leaveRequest, $data['cancel_reason'], $request->user());

        return back()->with('success', 'Leave cancelled — days released back to the balance.');
    }

    /** GET /hr/leaves/{leaveRequest}/document — authorised attachment stream. */
    public function document(LeaveRequest $leaveRequest)
    {
        return $this->service->documentStream($leaveRequest);
    }

    /** POST /hr/leaves/balances/adjust */
    public function adjustBalance(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'staff_id' => 'required|integer',
            'leave_type_id' => 'required|integer',
            'year' => 'required|integer|min:2000|max:2100',
            'entitled_days' => 'nullable|numeric|min:0|max:400',
            'carried_forward_days' => 'nullable|numeric|min:0|max:400',
            'manual_adjustment_days' => 'required|numeric|between:-400,400',
            'notes' => 'required|string|max:500',
        ]);

        $staff = Staff::query()->find($data['staff_id']);
        $type = LeaveType::query()->forBranch(TenantContext::branchId())->find($data['leave_type_id']);
        if (! $staff || ! $type) {
            return back()->withErrors(['staff_id' => 'Unknown staff or leave type for this facility.']);
        }

        $this->service->adjustBalance(
            $staff, $type, (int) $data['year'],
            isset($data['entitled_days']) ? (float) $data['entitled_days'] : null,
            isset($data['carried_forward_days']) ? (float) $data['carried_forward_days'] : null,
            (float) $data['manual_adjustment_days'],
            $data['notes'], $request->user()
        );

        return back()->with('success', 'Leave balance updated.');
    }

    /** GET /hr/leaves-export — audited CSV (S-16). */
    public function export(Request $request): StreamedResponse
    {
        $status = in_array($request->query('status'), LeaveRequest::STATUSES, true) ? $request->query('status') : null;
        $year = (int) ($request->integer('year') ?: now()->year);

        AuditLogger::record('export', null, new: ['status' => $status, 'year' => $year],
            module: 'hr', pageKey: 'B13.2', reason: "Leave register CSV exported ({$year})", user: $request->user());

        $requests = LeaveRequest::query()
            ->with(['staff:id,code,name', 'leaveType:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->whereYear('starts_at', $year)
            ->orderBy('starts_at')
            ->cursor();

        return response()->streamDownload(function () use ($requests) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Staff code', 'Staff', 'Type', 'From', 'To', 'Days', 'Status', 'Reason', 'Approved by', 'Requested']);
            foreach ($requests as $r) {
                fputcsv($out, [
                    $r->staff?->code, $r->staff?->name, $r->leaveType?->name,
                    $r->starts_at->toDateString(), $r->ends_at->toDateString(),
                    (float) $r->days_count, $r->status, $r->reason,
                    $r->approvedBy?->name, $r->created_at->toDateTimeString(),
                ]);
            }
            fclose($out);
        }, "leave_register_{$year}.csv", ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-cache, no-store, must-revalidate']);
    }

    protected function date($v): ?string
    {
        try {
            return $v ? Carbon::parse($v)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
