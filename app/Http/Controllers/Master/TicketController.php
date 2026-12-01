<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Mail\SystemTestEmail;
use App\Mail\TicketCreated;
use App\Models\Master\Approval;
use App\Models\Master\Attachment;
use App\Models\Master\ConsumableItem;
use App\Models\Master\Department;
use App\Models\Master\DepartmentCategory;
use App\Models\Master\Impact;
use App\Models\Master\Priority;
use App\Models\Master\ProblemCategory;
use App\Models\Master\Status;
use App\Models\Master\Ticket;
use App\Models\Master\TicketCategory;
// Model
use App\Models\Master\TicketFormSchema;
use App\Models\Master\TicketHistory;
use App\Models\Master\Urgency;
use App\Models\User;
use App\Services\AtkRtkRequesterQr;
use App\Services\ConsumableStockService;
use App\Services\ConsumptionSlaService;
use App\Services\GaRequestFindingReportService;
use App\Services\LrtjSpaceMobileNotificationService;
use App\Services\LrtjSpacePortalSignatureService;
use App\Services\SatsetApprovalDecisionService;
use App\Services\SatsetInitialApprovalService;
use App\Services\SatsetPendingApprovalSyncService;
use App\Support\AtkRtkGoodsIssue;
use App\Support\ConsumptionType;
use App\Support\GaAccess;
use App\Support\GaSubmissionDelivery;
use App\Support\GaSubmissionTiming;
use App\Support\ItAccess;
use App\Support\SatsetRequesterPolicy;
use App\Support\ServiceDomains;
use App\Support\SppdAccess;
use App\Support\TicketAccess;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class TicketController extends Controller
{
    private const PUBLIC_REPORTER_EMAIL_RULES = [
        'required',
        'email',
        'max:255',
        'regex:/^[^@\s]+@lrtjakarta\.co\.id$/i',
    ];

    /**
     * @return array{0: Ticket, 1: bool}
     */
    private function createTicketOnce(string $submissionToken, Closure $create): array
    {
        $existing = Ticket::where('submission_token', $submissionToken)->first();

        if ($existing) {
            return [$existing, true];
        }

        try {
            return [GaSubmissionTiming::measure('ticket_persist', $create), false];
        } catch (QueryException $exception) {
            $existing = Ticket::where('submission_token', $submissionToken)->first();

            if ($existing) {
                return [$existing, true];
            }

            throw $exception;
        }
    }

    private function submissionToken(Request $request): string
    {
        $token = (string) ($request->input('submission_token') ?: $request->header('Idempotency-Key'));

        if (! Str::isUuid($token)) {
            $token = (string) Str::uuid();
        }

        $request->merge(['submission_token' => $token]);

        return $token;
    }

    private function consumptionEndDateRules(Request $request): array
    {
        return [
            'required',
            'date',
            'after_or_equal:payload.event_date',
        ];
    }

    private function consumptionEndTimeRules(Request $request): array
    {
        return [
            'required',
            'date_format:H:i',
            function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                try {
                    $startsAt = Carbon::parse($request->input('payload.event_date').' '.$request->input('payload.start_time'));
                    $endsAt = Carbon::parse($request->input('payload.event_end_date').' '.$value);
                } catch (\Throwable) {
                    return;
                }

                if ($endsAt->lessThanOrEqualTo($startsAt)) {
                    $fail('Tanggal dan waktu selesai harus setelah tanggal dan waktu mulai.');
                }
            },
        ];
    }

    /**
     * Display requests landing menu.
     */
    public function index()
    {
        $user = auth()->user();
        $isAdmin = \App\Support\AccountAccess::isAdmin($user);
        $isSppdOperator = SppdAccess::isOperator($user);

        $baseQuery = ItAccess::constrainVisible(Ticket::query(), $user)
            ->when(! $isAdmin, fn ($query) => $query->where(function ($visible) use ($user, $isSppdOperator) {
                $visible->where('requester_id', $user->id)
                    ->when(! $isSppdOperator, fn ($query) => $query
                        ->orWhereHas('approvals', fn ($approval) => $approval->where('approver_id', $user->id)));
            }));

        $stats = [
            'total' => (clone $baseQuery)->count(),
            'open' => (clone $baseQuery)->whereHas('status', fn ($query) => $query->where('name', 'Open'))->count(),
            'in_progress' => (clone $baseQuery)->whereHas('status', fn ($query) => $query->where('name', 'In Progress'))->count(),
            'completed' => (clone $baseQuery)->whereHas('status', fn ($query) => $query->whereIn('name', ['Resolved', 'Closed']))->count(),
            'pending_approvals' => Approval::query()
                ->whereHas('request', fn ($tickets) => ItAccess::constrainVisible($tickets, $user))
                ->when($isSppdOperator,
                    fn ($query) => $query->whereHas('request', fn ($tickets) => $tickets->where('requester_id', $user->id)),
                    fn ($query) => $query->when(! $isAdmin, fn ($approvals) => $approvals->where('approver_id', $user->id)),
                )
                ->where('status', 'Pending')
                ->count(),
        ];

        return view('ticket.menu', compact('stats'));
    }

    public function approvalsIndex(Request $request)
    {
        $user = auth()->user();
        $statusFilter = $request->get('approval_status', 'Pending');
        $visible = Approval::query()
            ->whereHas('request', fn ($tickets) => ItAccess::constrainVisible($tickets, $user))
            ->when(\App\Support\AccountAccess::isAdmin($user),
                fn ($query) => $query->where(fn ($approvals) => $approvals->where('approver_id', $user->id)
                    ->orWhereHas('request', fn ($tickets) => \App\Support\Sppd::excludeFrom($tickets))),
                fn ($query) => $query->where('approver_id', $user->id),
            );

        $approvals = (clone $visible)
            ->with(['request.requester', 'request.status', 'request.priority', 'approver'])
            ->when($statusFilter !== 'all', fn ($query) => $query->where('status', $statusFilter))
            ->latest()
            ->paginate(10);

        $pendingCount = $visible->where('status', 'Pending')->count();

        return view('ticket.approvals', compact('approvals', 'pendingCount', 'statusFilter'));
    }

    /**
     * Display every ticket visible to the current user.
     */
    public function ticketsIndex(Request $request)
    {
        $user = auth()->user();
        $isAdmin = \App\Support\AccountAccess::isAdmin($user);
        $isSppdOperator = SppdAccess::isOperator($user);
        $search = $request->get('search');
        $statusId = $request->get('status_id');
        $priorityId = $request->get('priority_id');
        $categoryId = $request->get('category_id');
        $departmentId = $request->get('department_id');

        $tickets = ItAccess::constrainVisible(Ticket::with(['requester', 'category', 'priority', 'status', 'impact', 'urgency']), $user)
            ->tap(fn ($query) => \App\Support\Sppd::excludeFrom($query))
            ->when(! $isAdmin, fn ($query) => $query->where(function ($visible) use ($user, $isSppdOperator) {
                $visible->where('requester_id', $user->id)
                    ->when(! $isSppdOperator, fn ($query) => $query
                        ->orWhereHas('approvals', fn ($approval) => $approval->where('approver_id', $user->id)));
            }))
            ->when($search, function ($query, $searchValue) {
                $query->where(function ($builder) use ($searchValue) {
                    $builder->where('title', 'like', '%'.$searchValue.'%')
                        ->orWhere('ticket_no', 'like', '%'.$searchValue.'%')
                        ->orWhereHas('requester', function ($subQuery) use ($searchValue) {
                            $subQuery->where('name', 'like', '%'.$searchValue.'%');
                        });
                });
            })
            ->when($statusId, fn ($query) => $query->where('status_id', $statusId))
            ->when($priorityId, fn ($query) => $query->where('priority_id', $priorityId))
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->when($request->query('service'), fn ($query, $code) => \App\Support\TicketServiceDomain::filter($query, $code))
            ->when($departmentId, fn ($query) => $query->where('department_id', $departmentId))
            ->latest()
            ->paginate(10);

        $tickets->appends($request->query());
        $serviceOptions = collect(ServiceDomains::catalog())->pluck('name', 'code')->all();
        $users = User::all();
        $priority = Priority::all();
        $status = Status::all();
        $categories = ProblemCategory::all();
        $departments = Department::all();
        $indexRoute = 'ticket.mine';
        $pageTitle = $isAdmin ? 'Semua Tiket' : 'Tiket Saya';
        $pageSubtitle = $isAdmin
            ? 'Pantau seluruh tiket dari semua requester dan semua jenis permintaan.'
            : ($isSppdOperator ? 'Pantau tiket yang Anda ajukan.' : 'Pantau tiket yang pernah Anda ajukan atau yang pernah Anda proses sebagai approver.');
        $resetRoute = route($indexRoute);
        $createButtonLabel = 'Buat Permintaan';
        $createActions = [
            [
                'label' => 'Permintaan Konsumsi',
                'description' => 'Konsumsi rapat atau kegiatan',
                'icon' => 'bi-cup-hot',
                'route' => 'ticket.konsumsi.create',
            ],
            [
                'label' => 'Permintaan ATK / RTK',
                'description' => 'Barang alat tulis dan rumah tangga kantor',
                'icon' => 'bi-box-seam',
                'route' => 'ticket.atk-rtk.create',
            ],
            [
                'label' => 'GA Permintaan & Temuan',
                'description' => 'Laporan fasilitas dan kebutuhan operasional GA',
                'icon' => 'bi-building-gear',
                'route' => 'ticket.ga-permintaan-temuan.create',
            ],
        ];

        $createActions[] = ['label' => 'Pengajuan Pengadaan Barang', 'description' => 'Pengadaan melalui tim Procurement', 'icon' => 'bi-cart-check', 'route' => 'procurement.create'];

        $createActions[] = ['label' => 'Layanan IT', 'description' => 'Gangguan dan permintaan layanan IT', 'icon' => 'bi-laptop', 'route' => 'it.request'];

        if ($request->ajax()) {
            return view('ticket.index', compact('tickets', 'status', 'priority', 'categories', 'users', 'departments', 'indexRoute', 'pageTitle', 'pageSubtitle', 'resetRoute', 'createButtonLabel', 'createActions', 'serviceOptions'))->render();
        }

        return view('ticket.index', compact('tickets', 'status', 'priority', 'categories', 'users', 'departments', 'indexRoute', 'pageTitle', 'pageSubtitle', 'resetRoute', 'createButtonLabel', 'createActions', 'serviceOptions'));
    }

    public function gaRequestsIndex(Request $request)
    {
        $this->ensureGaOperationAccess();

        $search = $request->get('search');
        $statusId = $request->get('status_id');
        $priorityId = $request->get('priority_id');
        $categoryId = $request->get('category_id');
        $departmentId = $request->get('department_id');
        $requestType = $request->get('request_type');
        $gaRequestTypes = ['consumption', 'atk_rtk', 'ga_request_finding'];

        $tickets = Ticket::with(['requester', 'category', 'priority', 'status', 'impact', 'urgency'])
            ->whereIn('payload->request_type', $gaRequestTypes)
            ->whereNot(fn ($it) => ItAccess::constrainIt($it))
            ->when(in_array($requestType, $gaRequestTypes, true), fn ($query) => $query->where('payload->request_type', $requestType))
            ->when($search, function ($query, $searchValue) {
                $query->where(function ($builder) use ($searchValue) {
                    $builder->where('title', 'like', '%'.$searchValue.'%')
                        ->orWhere('ticket_no', 'like', '%'.$searchValue.'%')
                        ->orWhereHas('requester', function ($subQuery) use ($searchValue) {
                            $subQuery->where('name', 'like', '%'.$searchValue.'%');
                        });
                });
            })
            ->when($statusId, fn ($query) => $query->where('status_id', $statusId))
            ->when($priorityId, fn ($query) => $query->where('priority_id', $priorityId))
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->when($departmentId, fn ($query) => $query->where('department_id', $departmentId))
            ->latest()
            ->paginate(10);

        $users = User::all();
        $priority = Priority::all();
        $status = Status::all();
        $categories = ProblemCategory::all();
        $departments = Department::all();
        $indexRoute = 'ticket.ga-requests';
        $pageTitle = 'Permintaan GA';
        $pageSubtitle = 'Pantau permintaan konsumsi, ATK/RTK, dan laporan Permintaan/Temuan yang masuk ke tim GA.';
        $resetRoute = route($indexRoute);
        $requestTypeOptions = [
            'consumption' => 'Permintaan Konsumsi',
            'atk_rtk' => 'Permintaan ATK/RTK',
            'ga_request_finding' => 'GA Permintaan & Temuan',
        ];
        $createActions = [
            [
                'label' => 'Permintaan / Temuan',
                'description' => 'Laporan fasilitas dan kebutuhan operasional GA',
                'icon' => 'bi-qr-code-scan',
                'route' => 'ticket.ga-permintaan-temuan.create',
            ],
            [
                'label' => 'Permintaan Konsumsi',
                'description' => 'Konsumsi rapat atau kegiatan',
                'icon' => 'bi-cup-hot',
                'route' => 'ticket.konsumsi.create',
            ],
            [
                'label' => 'Permintaan ATK / RTK',
                'description' => 'Barang alat tulis dan rumah tangga kantor',
                'icon' => 'bi-box-seam',
                'route' => 'ticket.atk-rtk.create',
            ],
        ];
        $createButtonLabel = 'Buat Permintaan GA';

        if ($request->ajax()) {
            return view('ticket.index', compact('tickets', 'status', 'priority', 'categories', 'users', 'departments', 'indexRoute', 'pageTitle', 'pageSubtitle', 'resetRoute', 'requestTypeOptions', 'createActions', 'createButtonLabel'))->render();
        }

        return view('ticket.index', compact('tickets', 'status', 'priority', 'categories', 'users', 'departments', 'indexRoute', 'pageTitle', 'pageSubtitle', 'resetRoute', 'requestTypeOptions', 'createActions', 'createButtonLabel'));
    }

    public function create()
    {
        return view('ticket.create', $this->getTicketFormData());
    }

    public function createConsumption()
    {
        return view('ticket.create-consumption', $this->getTicketFormData([
            'serviceRequestId' => $this->getBumTicketCategoryId(),
            'consumptionCategoryId' => $this->getConsumptionCategoryId(),
            'approvers' => $this->getApproverUsers(),
            'mediumPriorityId' => Priority::where('name', 'Medium')->value('id'),
            'mediumImpactId' => Impact::where('name', 'Medium')->value('id'),
            'mediumUrgencyId' => Urgency::where('name', 'Medium')->value('id'),
        ]));
    }

    public function createPublicRequests()
    {
        return view('ticket.public-requests');
    }

    public function createPublicConsumption()
    {
        return view('ticket.create-consumption', $this->getTicketFormData([
            'isPublic' => true,
            'serviceRequestId' => $this->getBumTicketCategoryId(),
            'consumptionCategoryId' => $this->getConsumptionCategoryId(),
            'mediumPriorityId' => Priority::where('name', 'Medium')->value('id'),
            'mediumImpactId' => Impact::where('name', 'Medium')->value('id'),
            'mediumUrgencyId' => Urgency::where('name', 'Medium')->value('id'),
        ]));
    }

    public function createAtkRtk()
    {
        return view('ticket.create-atk-rtk', $this->getTicketFormData([
            'serviceRequestId' => $this->getBumTicketCategoryId(),
            'atkRtkCategoryId' => $this->getAtkRtkCategoryId(),
            'approvers' => $this->getApproverUsers(),
            'mediumPriorityId' => Priority::where('name', 'Medium')->value('id'),
            'mediumImpactId' => Impact::where('name', 'Medium')->value('id'),
            'mediumUrgencyId' => Urgency::where('name', 'Medium')->value('id'),
            'consumableItems' => ConsumableItem::where('is_active', true)->orderBy('name')->get(),
            'approvalThreshold' => config('bum.atk_rtk_manager_approval_threshold', 100000),
        ]));
    }

    public function createPublicAtkRtk()
    {
        return view('ticket.create-atk-rtk', $this->getTicketFormData([
            'isPublic' => true,
            'serviceRequestId' => $this->getBumTicketCategoryId(),
            'atkRtkCategoryId' => $this->getAtkRtkCategoryId(),
            'approvers' => $this->getApproverUsers(),
            'mediumPriorityId' => Priority::where('name', 'Medium')->value('id'),
            'mediumImpactId' => Impact::where('name', 'Medium')->value('id'),
            'mediumUrgencyId' => Urgency::where('name', 'Medium')->value('id'),
            'consumableItems' => ConsumableItem::where('is_active', true)->orderBy('name')->get(),
            'approvalThreshold' => config('bum.atk_rtk_manager_approval_threshold', 100000),
        ]));
    }

    public function createGaRequestFinding()
    {
        return view('ticket.create-ga-permintaan-temuan', $this->getTicketFormData([
            'serviceRequestId' => $this->getBumTicketCategoryId(),
            'gaRequestFindingCategoryId' => $this->getGaRequestFindingCategoryId(),
            'mediumPriorityId' => Priority::where('name', 'Medium')->value('id'),
            'mediumImpactId' => Impact::where('name', 'Medium')->value('id'),
            'mediumUrgencyId' => Urgency::where('name', 'Medium')->value('id'),
        ]));
    }

    public function createPublicGaRequestFinding()
    {
        return view('ticket.create-ga-permintaan-temuan', $this->getTicketFormData([
            'isPublic' => true,
            'serviceRequestId' => $this->getBumTicketCategoryId(),
            'gaRequestFindingCategoryId' => $this->getGaRequestFindingCategoryId(),
            'mediumPriorityId' => Priority::where('name', 'Medium')->value('id'),
            'mediumImpactId' => Impact::where('name', 'Medium')->value('id'),
            'mediumUrgencyId' => Urgency::where('name', 'Medium')->value('id'),
        ]));
    }

    public function warehouseAtkRtk()
    {
        $atkTicketsQuery = Ticket::with(['requester', 'status'])
            ->where('payload->request_type', 'atk_rtk');

        $stats = [
            'waiting_review' => (clone $atkTicketsQuery)->where('payload->workflow_status', 'WAITING_BUM_REVIEW')->count(),
            'waiting_procurement' => (clone $atkTicketsQuery)->where('payload->workflow_status', 'WAITING_PROCUREMENT')->count(),
            'ready_to_handover' => (clone $atkTicketsQuery)->where('payload->workflow_status', 'READY_TO_HANDOVER')->count(),
            'handed_over' => (clone $atkTicketsQuery)->where('payload->workflow_status', 'HANDED_OVER')->count(),
        ];

        $activeTickets = (clone $atkTicketsQuery)
            ->whereIn('payload->workflow_status', [
                'WAITING_BUM_REVIEW',
                'STOCK_CHECKED',
                'WAITING_PROCUREMENT',
                'READY_TO_HANDOVER',
            ])
            ->latest()
            ->paginate(10);

        $lowStockItems = ConsumableItem::where('is_active', true)
            ->whereColumn('small_stock', '<=', 'minimum_stock')
            ->orderBy('name')
            ->take(8)
            ->get();

        return view('ticket.warehouse-atk-rtk', compact('stats', 'activeTickets', 'lowStockItems'));
    }

    public function sendTestEmail()
    {
        $user = auth()->user();

        if (! $user || empty($user->email)) {
            return redirect()->back()->with('error', 'Email user login belum tersedia, jadi test email tidak bisa dikirim.');
        }

        try {
            Mail::to($user->email)->send(new SystemTestEmail($user));
            Log::info('Test email berhasil dikirim ke user login: '.$user->email);

            return redirect()->back()->with('success', 'Test email berhasil dikirim ke '.$user->email);
        } catch (\Exception $e) {
            Log::error('Gagal mengirim test email ke user login: '.$user->email.'. Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'Test email gagal dikirim: '.$e->getMessage());
        }
    }

    private function flattenCategories($categories, $prefix = '')
    {
        $result = [];

        foreach ($categories as $category) {
            // Masukkan kategori saat ini ke array baru
            $result[] = [
                'id' => $category->id,
                'name' => $prefix.$category->name, // Gabungkan prefix (strip) dengan nama
            ];

            // Jika punya anak, panggil fungsi ini lagi (Rekursif)
            // Tambahkan prefix '— ' untuk level anak
            if ($category->children->count() > 0) {
                $result = array_merge(
                    $result,
                    $this->flattenCategories($category->children, $prefix.'— ')
                );
            }
        }

        return $result;
    }

    private function getTicketFormData(array $extra = [])
    {
        $rootCategories = ProblemCategory::whereNull('parent_id')
            ->with('children')
            ->get();

        return array_merge([
            'status' => Status::all(),
            'priority' => Priority::all(),
            'categories' => $this->flattenCategories($rootCategories),
            'priorities' => Priority::all(),
            'impacts' => Impact::all(),
            'urgencies' => Urgency::all(),
            'statuses' => Status::all(),
            'categoryticket' => TicketCategory::all(),
        ], $extra);
    }

    private function getDefaultPriorityId()
    {
        return Priority::where('name', 'Medium')->value('id') ?? Priority::value('id');
    }

    private function getDefaultImpactId()
    {
        return Impact::where('name', 'Medium')->value('id') ?? Impact::value('id');
    }

    private function getDefaultUrgencyId()
    {
        return Urgency::where('name', 'Medium')->value('id') ?? Urgency::value('id');
    }

    private function getDefaultTicketCategoryId()
    {
        return TicketCategory::where('code', 'SR')->value('id')
            ?? TicketCategory::where('name', 'Service Request')->value('id')
            ?? TicketCategory::value('id');
    }

    private function getBumTicketCategoryId()
    {
        return TicketCategory::firstOrCreate(
            ['code' => 'BUM'],
            [
                'name' => 'Layanan BUM',
                'description' => 'Layanan Bagian Umum untuk ATK/RTK, konsumsi rapat, dan barang habis pakai.',
            ]
        )->id;
    }

    private function getApproverUsers()
    {
        $users = User::where('id', '!=', auth()->id())
            ->whereIn('role', ['approver', 'manager', 'admin'])
            ->orderBy('name')
            ->get();

        if ($users->isNotEmpty()) {
            return $users;
        }

        return User::where('id', '!=', auth()->id())
            ->orderBy('name')
            ->get();
    }

    private function getConsumptionCategoryId()
    {
        $query = ProblemCategory::query();

        foreach (['konsumsi', 'umum', 'general', 'ga', 'support'] as $index => $keyword) {
            $method = $index === 0 ? 'where' : 'orWhere';
            $query->{$method}('name', 'like', '%'.$keyword.'%');
        }

        return $query->value('id')
            ?? ProblemCategory::firstOrCreate(
                ['code' => 'KONSUMSI'],
                [
                    'name' => 'Permintaan Konsumsi Rapat',
                    'description' => 'Kategori request BUM untuk konsumsi rapat dan kegiatan.',
                ]
            )->id;
    }

    private function getAtkRtkCategoryId()
    {
        return ProblemCategory::where('code', 'ATKRTK')->value('id')
            ?? ProblemCategory::where('name', 'like', '%ATK%')->value('id')
            ?? ProblemCategory::firstOrCreate(
                ['code' => 'ATKRTK'],
                [
                    'name' => 'Permintaan ATK/RTK',
                    'description' => 'Kategori request BUM untuk alat tulis kantor dan rumah tangga kantor.',
                ]
            )->id;
    }

    private function getGaRequestFindingCategoryId()
    {
        return ProblemCategory::where('code', 'GAQR')->value('id')
            ?? ProblemCategory::where('name', 'like', '%Permintaan dan Temuan%')->value('id')
            ?? ProblemCategory::firstOrCreate(
                ['code' => 'GAQR'],
                [
                    'name' => 'GA Permintaan dan Temuan',
                    'description' => 'Kategori laporan QR Code Bagian Umum untuk dukungan permintaan dan temuan.',
                ]
            )->id;
    }

    private function getRequestTypeLabel(string $requestType): string
    {
        return match ($requestType) {
            'consumption' => 'Permintaan Konsumsi',
            'atk_rtk' => 'ATK / RTK',
            'ga_request_finding' => 'GA Permintaan & Temuan',
            default => 'General',
        };
    }

    private function getWorkflowSteps(string $requestType): array
    {
        if ($requestType === 'consumption') {
            return [
                'Karyawan mengajukan form permintaan konsumsi',
                'Atasan melakukan approval',
                'Bagian Umum melakukan verifikasi',
                'Approval Bagian Umum menentukan lanjut ke vendor atau revisi',
                'Vendor melakukan pemesanan dan pesanan diterima',
                'Karyawan menyerahkan bundle pertanggungjawaban ke Bagian Umum',
                'Proses selesai',
            ];
        }

        if ($requestType === 'atk_rtk') {
            return [
                'Pengajuan kebutuhan ATK/RTK dibuat oleh pemohon',
                'Permintaan diverifikasi oleh unit terkait',
                'Pengadaan atau distribusi barang diproses',
                'Barang diterima dan request ditutup',
            ];
        }

        if ($requestType === 'ga_request_finding') {
            return [
                'Pelapor scan QR dan mengisi laporan permintaan atau temuan',
                'Resepsionis atau admin Bagian Umum memonitor laporan masuk',
                'PIC Bagian Umum memberikan arahan tindak lanjut',
                'Petugas terkait menyelesaikan permintaan atau temuan',
                'Bukti penyelesaian dilaporkan dan diverifikasi PIC Bagian Umum',
                'Admin memperbarui rekap dan ticket ditutup',
            ];
        }

        return [
            'Request umum dibuat oleh pemohon',
            'Request ditindaklanjuti oleh unit terkait',
            'Status diperbarui sampai selesai',
        ];
    }

    private function buildPayload(string $requestType, array $payload): array
    {
        $payload = array_merge($payload, [
            'request_type' => $requestType,
            'request_label' => $this->getRequestTypeLabel($requestType),
            'submitted_at' => now()->toDateTimeString(),
            'workflow' => $this->getWorkflowSteps($requestType),
        ]);

        if ($requestType === 'atk_rtk') {
            unset($payload['manager_approval_setup']);
            $total = array_sum(array_map(fn ($item) => (float) ($item['line_total'] ?? 0), $payload['items'] ?? []));
            $totalQty = array_sum(array_map(fn ($item) => (int) ($item['quantity'] ?? 0), $payload['items'] ?? []));
            if ($total <= 0) {
                $total = ((int) ($payload['quantity'] ?? 0)) * ((float) ($payload['unit_price'] ?? 0));
                $totalQty = (int) ($payload['quantity'] ?? 0);
            }
            $threshold = config('bum.atk_rtk_manager_approval_threshold', 100000);
            $payload['total_estimated_amount'] = $total;
            $payload['total_quantity'] = $totalQty;
            $payload['approval_threshold'] = $threshold;
            $payload['workflow_status'] = $total >= $threshold ? 'WAITING_MANAGER_APPROVAL' : 'WAITING_BUM_REVIEW';
        } elseif ($requestType === 'consumption') {
            $payload = ConsumptionSlaService::initialize(ConsumptionType::normalize($payload));
            $payload['workflow_status'] = 'WAITING_MANAGER_APPROVAL';
        } elseif ($requestType === 'ga_request_finding') {
            $payload['workflow_status'] = 'WAITING_BUM_REVIEW';
        } else {
            $payload['workflow_status'] = 'SUBMITTED';
        }

        return $payload;
    }

    private function resolveTitle(string $requestType, array $validated, array $payload): string
    {
        if ($requestType === 'consumption') {
            return 'Permintaan Konsumsi - '.($payload['activity_name'] ?? 'Kegiatan');
        }

        if ($requestType === 'atk_rtk') {
            return 'Permintaan ATK/RTK - '.($payload['request_subject'] ?? 'Kebutuhan Operasional');
        }

        if ($requestType === 'ga_request_finding') {
            $typeLabel = $payload['report_type'] ?? 'Laporan';

            return 'GA '.$typeLabel.' - '.($payload['location'] ?? 'Lokasi');
        }

        return $validated['title'];
    }

    private function resolveDescription(string $requestType, array $validated, array $payload): ?string
    {
        if ($requestType === 'consumption') {
            return sprintf(
                'Permintaan konsumsi untuk %s pada %s di %s. Kebutuhan: %s.',
                $payload['activity_name'] ?? 'kegiatan',
                isset($payload['event_date'])
                    ? Carbon::parse($payload['event_date'])->format('d M Y')
                        .(isset($payload['event_end_date']) && $payload['event_end_date'] !== $payload['event_date']
                            ? ' - '.Carbon::parse($payload['event_end_date'])->format('d M Y')
                            : '')
                    : '-',
                $payload['location'] ?? '-',
                $payload['consumption_notes'] ?? ConsumptionType::label($payload)
            );
        }

        if ($requestType === 'atk_rtk') {
            $itemSummary = collect($payload['items'] ?? [])
                ->map(fn ($item) => ($item['item_name'] ?? 'Barang').' x '.($item['quantity'] ?? 0))
                ->implode(', ');

            return sprintf(
                'Permintaan %s untuk %s. Total qty: %s. Estimasi: Rp%s.',
                $payload['item_type'] ?? 'barang',
                $payload['delivery_location'] ?? '-',
                $payload['total_quantity'] ?? '-',
                number_format((float) ($payload['total_estimated_amount'] ?? 0), 0, ',', '.')
            ).($itemSummary ? ' Item: '.$itemSummary.'.' : '');
        }

        if ($requestType === 'ga_request_finding') {
            return sprintf(
                '%s Bagian Umum di %s. Detail: %s. Ekspektasi tindak lanjut: %s.',
                $payload['report_type'] ?? 'Laporan',
                $payload['location'] ?? '-',
                $payload['description'] ?? '-',
                $payload['expected_action'] ?? '-'
            );
        }

        return $validated['description'] ?? null;
    }

    private function enrichAtkRtkPayload(array $payload): array
    {
        $rows = collect($payload['items'] ?? [])
            ->filter(fn ($row) => ! empty($row['item_id']) && (int) ($row['quantity'] ?? 0) > 0)
            ->values();

        if ($rows->isEmpty() && ! empty($payload['item_id'])) {
            $rows = collect([[
                'item_id' => $payload['item_id'],
                'quantity' => $payload['quantity'] ?? 1,
            ]]);
        }

        $masterItems = ConsumableItem::whereIn('id', $rows->pluck('item_id')->all())
            ->get()
            ->keyBy('id');

        $payload['items'] = $rows
            ->map(function ($row) use ($masterItems) {
                $item = $masterItems->get((int) $row['item_id']);
                if (! $item) {
                    return null;
                }

                $quantity = (int) $row['quantity'];
                $smallUnitPrice = (float) $item->unit_price;
                $conversionQty = max(1, (int) $item->conversion_qty);
                $largeUnitPrice = $smallUnitPrice * $conversionQty;

                return [
                    'item_id' => $item->id,
                    'item_code' => $item->code,
                    'item_name' => $item->name,
                    'large_uom' => $item->large_uom,
                    'small_uom' => $item->small_uom,
                    'conversion_qty' => $conversionQty,
                    'quantity' => $quantity,
                    'unit_price' => $smallUnitPrice,
                    'large_unit_price' => $largeUnitPrice,
                    'line_total' => $quantity * $smallUnitPrice,
                    'small_stock_at_request' => (int) $item->small_stock,
                    'big_stock_at_request' => (int) $item->current_stock,
                ];
            })
            ->filter()
            ->values()
            ->all();

        $payload['quantity'] = array_sum(array_map(fn ($row) => (int) ($row['quantity'] ?? 0), $payload['items']));
        $payload['unit_price'] = null;
        $payload['item_id'] = data_get($payload, 'items.0.item_id');
        $payload['item_name'] = data_get($payload, 'items.0.item_name');

        return $payload;
    }

    private function findDepartmentByKeywords(array $keywords): ?Department
    {
        $query = Department::query();

        foreach ($keywords as $index => $keyword) {
            $method = $index === 0 ? 'where' : 'orWhere';
            $query->{$method}('name', 'like', '%'.$keyword.'%');
        }

        return $query->first();
    }

    private function storeRequestAttachment(Request $request, Ticket $ticket, string $fieldName, string $attachmentType, ?User $uploader = null): void
    {
        if (! $request->hasFile($fieldName)) {
            return;
        }

        $file = $request->file($fieldName);
        $path = $file->store('request-attachments/'.$ticket->id, 'public');

        Attachment::create([
            'request_id' => $ticket->id,
            'uploaded_by' => $uploader?->id ?? auth()->id(),
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
            'attachment_type' => $attachmentType,
            'uploaded_at' => now(),
        ]);
    }

    private function findOrCreatePublicReporter(array $validated): User
    {
        $email = Str::lower($validated['reporter_email']);
        $name = $validated['reporter_name'] ?: Str::before($email, '@');
        $phone = data_get($validated, 'payload.reporter_phone') ?: '0';

        $user = User::firstOrNew(['email' => $email]);

        if (! $user->exists) {
            $user->name = $name;
            $user->password = Hash::make(Str::random(32));
            $this->setUserColumnIfExists($user, 'username', Str::before($email, '@'));
            $this->setUserColumnIfExists($user, 'phone', $phone);
            $this->setUserColumnIfExists($user, 'role', 'pelapor');
            $this->setUserColumnIfExists($user, 'user_type', 'public');
            $this->setUserColumnIfExists($user, 'kartu_uang_1', '-');
        } else {
            $user->name = $user->name ?: $name;
            if (Schema::hasColumn('users', 'phone')) {
                $user->phone = $user->phone ?: $phone;
            }
        }

        $user->save();

        return $user;
    }

    private function setUserColumnIfExists(User $user, string $column, mixed $value): void
    {
        if (Schema::hasColumn('users', $column)) {
            $user->{$column} = $value;
        }
    }

    public function storePublicGaRequestFinding(Request $request)
    {
        $submissionToken = $this->submissionToken($request);
        $request->merge([
            'request_type' => 'ga_request_finding',
            'ticket_category_id' => $this->getBumTicketCategoryId(),
            'category_id' => $this->getGaRequestFindingCategoryId(),
            'priority_id' => $request->input('priority_id') ?: $this->getDefaultPriorityId(),
            'impact_id' => $request->input('impact_id') ?: $this->getDefaultImpactId(),
            'urgency_id' => $request->input('urgency_id') ?: $this->getDefaultUrgencyId(),
        ]);

        $validated = $request->validate([
            'submission_token' => 'required|uuid',
            'reporter_name' => 'required|string|max:150',
            'reporter_email' => self::PUBLIC_REPORTER_EMAIL_RULES,
            'request_type' => 'required|in:ga_request_finding',
            'category_id' => 'required|exists:problem_categories,id',
            'priority_id' => 'nullable|exists:priorities,id',
            'impact_id' => 'nullable|exists:impacts,id',
            'urgency_id' => 'nullable|exists:urgencies,id',
            'ticket_category_id' => 'nullable|exists:ticket_categories,id',
            'payload' => 'nullable|array',
            'payload.report_type' => 'required|in:Permintaan,Temuan',
            'payload.location' => 'required|string|max:150',
            'payload.detail_location' => 'nullable|string|max:150',
            'payload.description' => 'required|string',
            'payload.expected_action' => 'nullable|string|max:255',
            'payload.reporter_phone' => 'nullable|string|max:30',
            'evidence_file' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ], [
            'reporter_email.regex' => 'Email harus menggunakan domain @lrtjakarta.co.id.',
            'evidence_file.required' => 'Bukti foto atau dokumen wajib dilampirkan.',
        ]);

        $requester = $this->findOrCreatePublicReporter($validated);
        $payload = $this->buildPayload('ga_request_finding', array_merge($validated['payload'] ?? [], [
            'reporter_name' => $requester->name,
            'reporter_email' => $requester->email,
            'submitted_from' => 'public',
        ]));

        $departments = DepartmentCategory::with('department')
            ->where('category_id', $validated['category_id'])
            ->get()
            ->pluck('department')
            ->filter();

        $assignedDepartment = $departments->first()
            ?: $this->findDepartmentByKeywords(['umum', 'general affairs', 'ga', 'procurement']);

        [$ticket, $duplicate] = $this->createTicketOnce($submissionToken, function () use ($validated, $payload, $requester, $assignedDepartment, $submissionToken) {
            return DB::transaction(function () use ($validated, $payload, $requester, $assignedDepartment, $submissionToken) {
                $ticket = Ticket::create([
                    'ticket_no' => $this->generateTicketNo($validated['category_id']),
                    'submission_token' => $submissionToken,
                    'requester_id' => $requester->id,
                    'department_id' => $assignedDepartment->id ?? null,
                    'assigned_department_id' => $assignedDepartment->id ?? null,
                    'category_id' => $validated['category_id'],
                    'title' => $this->resolveTitle('ga_request_finding', $validated, $payload),
                    'description' => $this->resolveDescription('ga_request_finding', $validated, $payload),
                    'priority_id' => $validated['priority_id'] ?? $this->getDefaultPriorityId(),
                    'impact_id' => $validated['impact_id'] ?? $this->getDefaultImpactId(),
                    'urgency_id' => $validated['urgency_id'] ?? $this->getDefaultUrgencyId(),
                    'ticket_category_id' => $validated['ticket_category_id'] ?? $this->getBumTicketCategoryId(),
                    'payload' => $payload,
                    'status_id' => Status::where('name', 'Open')->value('id') ?? 1,
                ]);

                TicketHistory::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => $requester->id,
                    'status_id' => $ticket->status_id,
                    'action' => 'Ticket dibuat (GA Permintaan & Temuan - Public)',
                ]);

                return $ticket;
            });
        });

        if ($duplicate) {
            return redirect()->route('public.ticket.ga-permintaan-temuan.create')
                ->with('success', 'Laporan sudah tercatat sebelumnya. Nomor ticket Anda: '.$ticket->ticket_no);
        }

        $this->storeRequestAttachment($request, $ticket, 'evidence_file', 'ga_report_evidence', $requester);

        if (config('satset.ticket_email_notifications.enabled', false)) {
            try {
                Mail::to($ticket->requester->email)
                    ->send(new TicketCreated($ticket, 'requester'));
                Log::info("Email ticket public terkirim ke pengaju: {$ticket->requester->email}");
            } catch (\Exception $e) {
                Log::error("Gagal kirim email ticket public ke pengaju: {$ticket->requester->email}. Error: ".$e->getMessage());
            }

            foreach ($departments as $dep) {
                if ($dep && $dep->email) {
                    try {
                        Mail::to($dep->email)
                            ->send(new TicketCreated($ticket, 'department'));
                        Log::info("Email ticket public terkirim ke departemen: {$dep->email}");
                    } catch (\Exception $e) {
                        Log::error("Gagal kirim email ticket public ke departemen: {$dep->email}. Error: ".$e->getMessage());
                    }
                }
            }
        }

        return redirect()->route('public.ticket.ga-permintaan-temuan.create')
            ->with('success', 'Laporan berhasil dikirim. Nomor ticket Anda: '.$ticket->ticket_no);
    }

    /**
     * @return array{0: Ticket, 1: bool}
     */
    private function createPublicTicketFromPayload(array $validated, array $payload, User $requester, string $requestType, string $submissionToken): array
    {
        $departments = DepartmentCategory::with('department')
            ->where('category_id', $validated['category_id'])
            ->get()
            ->pluck('department')
            ->filter();

        $assignedDepartment = $departments->first()
            ?: $this->findDepartmentByKeywords(['umum', 'general affairs', 'ga', 'procurement']);

        return $this->createTicketOnce($submissionToken, function () use ($validated, $payload, $requester, $requestType, $assignedDepartment, $submissionToken) {
            return DB::transaction(function () use ($validated, $payload, $requester, $requestType, $assignedDepartment, $submissionToken) {
                $ticket = Ticket::create([
                    'ticket_no' => $this->generateTicketNo($validated['category_id']),
                    'submission_token' => $submissionToken,
                    'requester_id' => $requester->id,
                    'department_id' => $assignedDepartment->id ?? null,
                    'assigned_department_id' => $assignedDepartment->id ?? null,
                    'category_id' => $validated['category_id'],
                    'title' => $this->resolveTitle($requestType, $validated, $payload),
                    'description' => $this->resolveDescription($requestType, $validated, $payload),
                    'priority_id' => $validated['priority_id'] ?? $this->getDefaultPriorityId(),
                    'impact_id' => $validated['impact_id'] ?? $this->getDefaultImpactId(),
                    'urgency_id' => $validated['urgency_id'] ?? $this->getDefaultUrgencyId(),
                    'ticket_category_id' => $validated['ticket_category_id'] ?? $this->getBumTicketCategoryId(),
                    'payload' => $payload,
                    'status_id' => Status::where('name', 'Open')->value('id') ?? 1,
                ]);

                TicketHistory::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => $requester->id,
                    'status_id' => $ticket->status_id,
                    'action' => 'Ticket dibuat ('.$this->getRequestTypeLabel($requestType).' - Public)',
                ]);

                if (! app(AtkRtkRequesterQr::class)->queueForSubmission($ticket)) {
                    $this->attachRequesterSignature($ticket, $requester, $requestType === 'consumption');
                }

                if (data_get($payload, 'workflow_status') === 'WAITING_MANAGER_APPROVAL') {
                    app(SatsetInitialApprovalService::class)->start($ticket);
                }

                return $ticket;
            });
        });
    }

    private function sendPublicTicketEmails(Ticket $ticket, int $categoryId): void
    {
        if (! config('satset.ticket_email_notifications.enabled', false)) {
            return;
        }

        try {
            GaSubmissionDelivery::sendMail($ticket, $ticket->requester->email, 'requester');
            Log::info("Email ticket public diproses untuk pengaju: {$ticket->requester->email}");
        } catch (\Exception $e) {
            Log::error("Gagal kirim email ticket public ke pengaju: {$ticket->requester->email}. Error: ".$e->getMessage());
        }

        $departments = DepartmentCategory::with('department')
            ->where('category_id', $categoryId)
            ->get()
            ->pluck('department')
            ->filter();

        foreach ($departments as $dep) {
            if ($dep && $dep->email) {
                try {
                    GaSubmissionDelivery::sendMail($ticket, $dep->email, 'department');
                    Log::info("Email ticket public diproses untuk departemen: {$dep->email}");
                } catch (\Exception $e) {
                    Log::error("Gagal kirim email ticket public ke departemen: {$dep->email}. Error: ".$e->getMessage());
                }
            }
        }
    }

    public function storePublicConsumption(Request $request)
    {
        $submissionToken = $this->submissionToken($request);
        $request->merge([
            'request_type' => 'consumption',
            'ticket_category_id' => $this->getBumTicketCategoryId(),
            'category_id' => $this->getConsumptionCategoryId(),
            'priority_id' => $request->input('priority_id') ?: $this->getDefaultPriorityId(),
            'impact_id' => $request->input('impact_id') ?: $this->getDefaultImpactId(),
            'urgency_id' => $request->input('urgency_id') ?: $this->getDefaultUrgencyId(),
        ]);

        $validated = $request->validate([
            'submission_token' => 'required|uuid',
            'reporter_name' => 'required|string|max:150',
            'reporter_email' => self::PUBLIC_REPORTER_EMAIL_RULES,
            'request_type' => 'required|in:consumption',
            'category_id' => 'required|exists:problem_categories,id',
            'priority_id' => 'nullable|exists:priorities,id',
            'impact_id' => 'nullable|exists:impacts,id',
            'urgency_id' => 'nullable|exists:urgencies,id',
            'ticket_category_id' => 'nullable|exists:ticket_categories,id',
            'payload' => 'nullable|array',
            'payload.activity_name' => 'required|string|max:150',
            'payload.event_type' => 'required|string|max:100',
            'payload.event_date' => 'required|date',
            'payload.event_end_date' => $this->consumptionEndDateRules($request),
            'payload.start_time' => 'required|date_format:H:i',
            'payload.end_time' => $this->consumptionEndTimeRules($request),
            'payload.location' => 'required|string|max:150',
            'payload.participant_count' => 'required|integer|min:1',
            'payload.consumption_type' => 'required|string|max:100',
            'payload.consumption_other' => ConsumptionType::OTHER_RULES,
            'payload.request_reason' => 'nullable|string|max:2000',
            'payload.organizer_unit' => 'nullable|string|max:150',
            'payload.pic_contact' => 'nullable|string|max:150',
            'payload.consumption_notes' => 'nullable|string',
            'accountability_bundle_file' => 'nullable|file|mimes:pdf,zip,rar|max:20480',
        ], [
            'reporter_email.regex' => 'Email harus menggunakan domain @lrtjakarta.co.id.',
        ]);

        $requester = $this->findOrCreatePublicReporter($validated);
        $payload = $this->buildPayload('consumption', array_merge($validated['payload'] ?? [], [
            'reporter_name' => $requester->name,
            'reporter_email' => $requester->email,
            'submitted_from' => 'public',
        ]));

        [$ticket, $duplicate] = $this->createPublicTicketFromPayload($validated, $payload, $requester, 'consumption', $submissionToken);

        if ($duplicate) {
            return redirect()->route('public.ticket.konsumsi.create')
                ->with('success', 'Permintaan konsumsi sudah tercatat sebelumnya. Nomor ticket Anda: '.$ticket->ticket_no);
        }

        $this->storeRequestAttachment($request, $ticket, 'accountability_bundle_file', 'accountability_bundle', $requester);
        $this->sendPublicTicketEmails($ticket, $validated['category_id']);

        return redirect()->route('public.ticket.konsumsi.create')
            ->with('success', 'Permintaan konsumsi berhasil dikirim. Nomor ticket Anda: '.$ticket->ticket_no);
    }

    public function storePublicAtkRtk(Request $request)
    {
        $submissionToken = $this->submissionToken($request);
        $request->merge([
            'request_type' => 'atk_rtk',
            'ticket_category_id' => $this->getBumTicketCategoryId(),
            'category_id' => $this->getAtkRtkCategoryId(),
            'priority_id' => $request->input('priority_id') ?: $this->getDefaultPriorityId(),
            'impact_id' => $request->input('impact_id') ?: $this->getDefaultImpactId(),
            'urgency_id' => $request->input('urgency_id') ?: $this->getDefaultUrgencyId(),
        ]);

        $validated = $request->validate([
            'submission_token' => 'required|uuid',
            'reporter_name' => 'required|string|max:150',
            'reporter_email' => self::PUBLIC_REPORTER_EMAIL_RULES,
            'request_type' => 'required|in:atk_rtk',
            'category_id' => 'required|exists:problem_categories,id',
            'priority_id' => 'nullable|exists:priorities,id',
            'impact_id' => 'nullable|exists:impacts,id',
            'urgency_id' => 'nullable|exists:urgencies,id',
            'ticket_category_id' => 'nullable|exists:ticket_categories,id',
            'payload' => 'nullable|array',
            'payload.request_subject' => 'required|string|max:150',
            'payload.item_type' => 'required|string|max:100',
            'payload.items' => 'required|array|min:1',
            'payload.items.*.item_id' => ['required', Rule::exists('consumable_items', 'id')->where('is_active', true)],
            'payload.items.*.quantity' => 'required|integer|min:1',
            'payload.supervisor_id' => 'nullable|exists:users,id',
            'payload.needed_date' => 'required|date',
            'payload.delivery_location' => 'required|string|max:150',
            'payload.recipient_pic' => 'nullable|string|max:150',
            'payload.reporter_phone' => 'nullable|string|max:30',
        ], [
            'reporter_email.regex' => 'Email harus menggunakan domain @lrtjakarta.co.id.',
        ]);

        $requester = $this->findOrCreatePublicReporter($validated);
        $payload = $this->buildPayload('atk_rtk', $this->enrichAtkRtkPayload(array_merge($validated['payload'] ?? [], [
            'reporter_name' => $requester->name,
            'reporter_email' => $requester->email,
            'submitted_from' => 'public',
        ])));

        if (! empty($payload['supervisor_id'])) {
            $payload['supervisor_name'] = User::whereKey($payload['supervisor_id'])->value('name');
        }

        [$ticket, $duplicate] = $this->createPublicTicketFromPayload($validated, $payload, $requester, 'atk_rtk', $submissionToken);

        if (! $duplicate) {
            $this->sendPublicTicketEmails($ticket, $validated['category_id']);
        }

        return $this->atkRtkSubmissionResponse($request, $ticket, $duplicate, true);
    }

    /**
     * Store a newly created ticket
     */
    public function store(Request $request)
    {
        $submissionToken = $this->submissionToken($request);
        $requestType = $request->input('request_type', 'general');

        $rules = [
            'submission_token' => 'required|uuid',
            'request_type' => 'required|in:general,consumption,atk_rtk,ga_request_finding',
            'category_id' => 'required|exists:problem_categories,id',
            'priority_id' => 'nullable|exists:priorities,id',
            'impact_id' => 'nullable|exists:impacts,id',
            'urgency_id' => 'nullable|exists:urgencies,id',
            'ticket_category_id' => 'nullable|exists:ticket_categories,id',
            'payload' => 'nullable|array',
        ];

        if ($requestType === 'consumption') {
            $rules = array_merge($rules, [
                'payload.activity_name' => 'required|string|max:150',
                'payload.event_type' => 'required|string|max:100',
                'payload.event_date' => 'required|date',
                'payload.event_end_date' => $this->consumptionEndDateRules($request),
                'payload.start_time' => 'required|date_format:H:i',
                'payload.end_time' => $this->consumptionEndTimeRules($request),
                'payload.location' => 'required|string|max:150',
                'payload.participant_count' => 'required|integer|min:1',
                'payload.consumption_type' => 'required|string|max:100',
                'payload.consumption_other' => ConsumptionType::OTHER_RULES,
                'payload.request_reason' => 'nullable|string|max:2000',
                'payload.supervisor_id' => 'nullable|exists:users,id',
                'accountability_bundle_file' => 'nullable|file|mimes:pdf,zip,rar|max:20480',
            ]);
        } elseif ($requestType === 'atk_rtk') {
            $rules = array_merge($rules, [
                'payload.request_subject' => 'required|string|max:150',
                'payload.item_type' => 'required|string|max:100',
                'payload.items' => 'required|array|min:1',
                'payload.items.*.item_id' => ['required', Rule::exists('consumable_items', 'id')->where('is_active', true)],
                'payload.items.*.quantity' => 'required|integer|min:1',
                'payload.supervisor_id' => 'nullable|exists:users,id',
                'payload.needed_date' => 'required|date',
                'payload.delivery_location' => 'required|string|max:150',
                'payload.recipient_pic' => 'nullable|string|max:150',
            ]);
        } elseif ($requestType === 'ga_request_finding') {
            $rules = array_merge($rules, [
                'payload.report_type' => 'required|in:Permintaan,Temuan',
                'payload.location' => 'required|string|max:150',
                'payload.detail_location' => 'nullable|string|max:150',
                'payload.description' => 'required|string',
                'payload.expected_action' => 'nullable|string|max:255',
                'payload.reporter_phone' => 'nullable|string|max:30',
                'evidence_file' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
            ]);
        } else {
            $rules = array_merge($rules, [
                'title' => 'required|string|max:150',
                'description' => 'nullable|string',
            ]);
        }

        $validated = $request->validate($rules, [
            'evidence_file.required' => 'Bukti foto atau dokumen wajib dilampirkan.',
        ]);

        if ($requestType === 'atk_rtk') {
            $validated['payload'] = $this->enrichAtkRtkPayload($validated['payload'] ?? []);
            $estimatedAmount = (float) data_get($validated, 'payload.total_estimated_amount', 0);
            if ($estimatedAmount <= 0) {
                $estimatedPayload = $this->buildPayload('atk_rtk', $validated['payload']);
                $estimatedAmount = (float) data_get($estimatedPayload, 'total_estimated_amount', 0);
            }
        }

        $departments = DepartmentCategory::with('department')
            ->where('category_id', $validated['category_id'])
            ->get()
            ->pluck('department')
            ->filter();

        $assignedDepartment = $departments->first();

        if (! $assignedDepartment && in_array($requestType, ['consumption', 'atk_rtk', 'ga_request_finding'], true)) {
            $assignedDepartment = $this->findDepartmentByKeywords(['umum', 'general affairs', 'ga', 'procurement']);
        }

        if ($requestType === 'consumption') {
            $validated['category_id'] = $this->getConsumptionCategoryId();
            $validated['ticket_category_id'] = $this->getBumTicketCategoryId();
        } elseif ($requestType === 'atk_rtk') {
            $validated['category_id'] = $this->getAtkRtkCategoryId();
            $validated['ticket_category_id'] = $this->getBumTicketCategoryId();
        } elseif ($requestType === 'ga_request_finding') {
            $validated['category_id'] = $this->getGaRequestFindingCategoryId();
            $validated['ticket_category_id'] = $this->getBumTicketCategoryId();
        }

        $payload = $this->buildPayload($requestType, $validated['payload'] ?? []);

        if (in_array($requestType, ['consumption', 'atk_rtk'], true) && ! empty($payload['supervisor_id'])) {
            $payload['supervisor_name'] = User::whereKey($payload['supervisor_id'])->value('name');
        }

        [$ticket, $duplicate] = $this->createTicketOnce($submissionToken, function () use ($validated, $payload, $requestType, $assignedDepartment, $submissionToken) {
            return DB::transaction(function () use ($validated, $payload, $requestType, $assignedDepartment, $submissionToken) {
                $ticketNo = $this->generateTicketNo($validated['category_id']);

                $ticket = Ticket::create([
                    'ticket_no' => $ticketNo,
                    'submission_token' => $submissionToken,
                    'requester_id' => auth()->id(),
                    'department_id' => $assignedDepartment->id ?? null,
                    'assigned_department_id' => $assignedDepartment->id ?? null,
                    'category_id' => $validated['category_id'],
                    'title' => $this->resolveTitle($requestType, $validated, $payload),
                    'description' => $this->resolveDescription($requestType, $validated, $payload),
                    'priority_id' => $validated['priority_id'] ?? $this->getDefaultPriorityId(),
                    'impact_id' => $validated['impact_id'] ?? $this->getDefaultImpactId(),
                    'urgency_id' => $validated['urgency_id'] ?? $this->getDefaultUrgencyId(),
                    'ticket_category_id' => $validated['ticket_category_id'] ?? $this->getDefaultTicketCategoryId(),
                    'payload' => $payload,
                    'status_id' => Status::where('name', 'Open')->value('id') ?? 1,
                ]);

                TicketHistory::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => auth()->id(),
                    'status_id' => $ticket->status_id,
                    'action' => 'Ticket dibuat ('.$this->getRequestTypeLabel($requestType).')',
                ]);

                if (! app(AtkRtkRequesterQr::class)->queueForSubmission($ticket)) {
                    $this->attachRequesterSignature($ticket, auth()->user(), $requestType === 'consumption');
                }

                if (data_get($payload, 'workflow_status') === 'WAITING_MANAGER_APPROVAL') {
                    app(SatsetInitialApprovalService::class)->start($ticket);
                }

                return $ticket;
            });
        });

        if (! $duplicate && $requestType === 'consumption') {
            $this->storeRequestAttachment($request, $ticket, 'accountability_bundle_file', 'accountability_bundle');
        } elseif (! $duplicate && $requestType === 'ga_request_finding') {
            $this->storeRequestAttachment($request, $ticket, 'evidence_file', 'ga_report_evidence');
        }

        if (! $duplicate && config('satset.ticket_email_notifications.enabled', false)) {
            try {
                GaSubmissionDelivery::sendMail($ticket, $ticket->requester->email, 'requester');
                Log::info("Email ticket diproses untuk pengaju: {$ticket->requester->email}");
            } catch (\Exception $e) {
                Log::error("Gagal kirim email ke pengaju: {$ticket->requester->email}. Error: ".$e->getMessage());
            }
        }

        if (! $duplicate && config('satset.ticket_email_notifications.enabled', false)) {
            foreach ($departments as $dep) {
                if ($dep && $dep->email) {
                    try {
                        GaSubmissionDelivery::sendMail($ticket, $dep->email, 'department');
                        Log::info("Email ticket diproses untuk departemen: {$dep->email}");
                    } catch (\Exception $e) {
                        Log::error("Gagal kirim email ke departemen: {$dep->email}. Error: ".$e->getMessage());
                    }
                }
            }
        }

        if ($requestType === 'consumption') {
            return redirect()->route('ticket.konsumsi.create')
                ->with('success', $duplicate
                    ? 'Permintaan konsumsi sudah tercatat sebelumnya. Nomor ticket: '.$ticket->ticket_no
                    : 'Permintaan konsumsi berhasil dibuat dan flow pengajuannya sudah tercatat.');
        }

        if ($requestType === 'atk_rtk') {
            return $this->atkRtkSubmissionResponse($request, $ticket, $duplicate);
        }

        if ($requestType === 'ga_request_finding') {
            return redirect()->route('ticket.ga-permintaan-temuan.create')
                ->with('success', $duplicate
                    ? 'Laporan sudah tercatat sebelumnya. Nomor ticket: '.$ticket->ticket_no
                    : 'Laporan GA Permintaan & Temuan berhasil dibuat.');
        }

        return redirect()->route('ticket.mine')->with(
            'success',
            $duplicate ? 'Ticket sudah tercatat sebelumnya. Nomor ticket: '.$ticket->ticket_no : 'Ticket berhasil dibuat dan email dikirim.'
        );
    }

    // schema
    public function getSchema($categoryId)
    {
        $schemaModel = TicketFormSchema::where('ticket_category_id', $categoryId)->first();

        // Return array kosong jika tidak ada schema khusus
        return response()->json($schemaModel ? $schemaModel->schema : []);
    }

    /**
     * Show single ticket
     */
    public function show(Request $request, Ticket $ticket)
    {
        abort_unless(
            TicketAccess::canView($request->user(), $ticket),
            403,
            'Anda tidak memiliki akses untuk melihat detail tiket ini.'
        );

        if (\App\Support\Sppd::is($ticket)) {
            return redirect()->route('sppd.show', $ticket);
        }

        if (is_numeric($request->route()->originalParameter('ticket'))) {
            return redirect()->route('ticket.show', $ticket);
        }

        $ticket->load(['requester', 'priority', 'status', 'department', 'assignedUser', 'assignedDepartment', 'approvals.approver', 'histories.user', 'comments.user', 'attachments']);
        $users = User::all();
        $departments = Department::all();
        $statuses = Status::all();
        $consumableItems = ConsumableItem::where('is_active', true)->orderBy('name')->get();

        return view('ticket.show', compact('ticket', 'users', 'departments', 'statuses', 'consumableItems'));
    }

    /**
     * Stream a ticket attachment inline without relying on the public/storage symlink.
     */
    public function viewAttachment(Request $request, Ticket $ticket, Attachment $attachment)
    {
        abort_if(\App\Support\Sppd::is($ticket), 404);
        abort_unless((int) $attachment->request_id === (int) $ticket->id, 404);

        $user = $request->user();
        abort_unless(TicketAccess::canView($user, $ticket), 403);

        $disk = Storage::disk('public');
        abort_unless($disk->exists($attachment->file_path), 404, 'File lampiran tidak ditemukan di penyimpanan.');

        return $disk->response(
            $attachment->file_path,
            $attachment->file_name,
            [
                'Content-Type' => $attachment->mime_type ?: $disk->mimeType($attachment->file_path),
                'X-Content-Type-Options' => 'nosniff',
            ],
            'inline'
        );
    }

    /**
     * Update ticket
     */
    public function update(Request $request, $id)
    {
        $ticket = Ticket::findOrFail($id);
        abort_if(\App\Support\ProcurementAccess::is($ticket), 404);
        abort_if(\App\Support\Sppd::is($ticket) || in_array($request->input('payload.request_type'), [\App\Support\Sppd::TYPE, \App\Support\ProcurementAccess::TYPE], true), 404);
        $this->ensureAdminAccess();

        $ticket->update($request->all());

        return response()->json([
            'success' => true,
            'message' => 'Ticket berhasil diperbarui.',
            'data' => $ticket,
        ]);
    }

    /**
     * Delete ticket
     */
    public function destroy($id)
    {
        $ticket = Ticket::findOrFail($id);
        abort_if(\App\Support\ProcurementAccess::is($ticket), 404);
        abort_if(\App\Support\Sppd::is($ticket), 404);
        $ticket->delete();

        return response()->json([
            'success' => true,
            'message' => 'Ticket berhasil dihapus.',
        ]);
    }

    protected function generateTicketNo($categoryId)
    {
        $category = ProblemCategory::find($categoryId);
        $categoryCode = $category ? strtoupper($category->code) : 'GEN';

        $datePart = Carbon::now()->format('mdy'); // mmddyy

        // ambil ticket terakhir hari ini untuk kategori tsb
        $lastTicket = Ticket::whereDate('created_at', Carbon::today())
            ->where('category_id', $categoryId)
            ->orderBy('created_at', 'desc')
            ->orderByDesc('id')
            ->first();

        if ($lastTicket) {
            // ambil 4 digit terakhir dari ticket_no
            $lastNumber = (int) substr($lastTicket->ticket_no, -4);
            $runningNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $runningNumber = '0001';
        }

        return "TCK-{$categoryCode}-{$datePart}-{$runningNumber}";
    }

    public function updateStatus(Request $request, Ticket $ticket)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        abort_if(\App\Support\ProcurementAccess::is($ticket), 404);
        abort_if(\App\Support\Sppd::is($ticket), 404);
        $this->ensureAdminAccess();

        $request->validate([
            'status_id' => 'required|exists:statuses,id',
        ]);

        $previousStatus = $ticket->status?->name;
        $selectedStatus = Status::findOrFail($request->status_id);
        $updates = ['status_id' => $selectedStatus->id];

        if (data_get($ticket->payload, 'request_type') === 'ga_request_finding') {
            $normalizedStatus = strtolower(trim((string) $selectedStatus->name));
            $payload = $ticket->payload ?? [];

            if ($normalizedStatus === 'closed') {
                $payload['workflow_status'] = 'CLOSED';
                $updates['payload'] = $payload;
                $updates['resolved_at'] = $ticket->resolved_at ?: now();
                $updates['closed_at'] = $ticket->closed_at ?: now();
            } elseif ($normalizedStatus === 'in progress') {
                $payload['workflow_status'] = 'IN_PROGRESS';
                $updates['payload'] = $payload;
                $updates['resolved_at'] = null;
                $updates['closed_at'] = null;
            }
        }

        $ticket->update($updates);

        // simpan ke history
        $ticket->histories()->create([
            'user_id' => auth()->id(),
            'status_id' => $selectedStatus->id,
            'action' => 'Status diupdate',
        ]);

        if (config('satset.ticket_email_notifications.enabled', false)) {
            try {
                Mail::to($ticket->requester->email)
                    ->send(new TicketCreated($ticket, 'requester', 'status_updated'));
                Log::info("Email update status terkirim ke pengaju: {$ticket->requester->email}");
            } catch (\Exception $e) {
                Log::error("Gagal kirim email update status ke pengaju: {$ticket->requester->email}. Error: ".$e->getMessage());
            }
        }

        $this->mobileNotifications()->notifyTicketStatusChanged($ticket->fresh(['requester', 'status']), auth()->user(), $previousStatus);

        return redirect()->back()->with('success', 'Status tiket berhasil diupdate dan notifikasi aplikasi dikirim.');
    }

    public function showAssignForm(Ticket $ticket)
    {
        $this->ensureAdminAccess();

        $users = User::all(); // list teknisi
        $departments = Department::all();

        return view('tickets.assign', compact('ticket', 'users', 'departments'));
    }

    public function assign(Request $request, Ticket $ticket)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        abort_if(\App\Support\ProcurementAccess::is($ticket), 404);
        abort_if(\App\Support\Sppd::is($ticket), 404);
        $this->ensureAdminAccess();

        $request->validate([
            'assigned_user_id' => 'nullable|exists:users,id',
            'assigned_department_id' => 'nullable|exists:departments,id',
        ]);

        $ticket->assigned_user_id = $request->assigned_user_id;
        $ticket->assigned_department_id = $request->assigned_department_id;
        $ticket->save();

        // ambil nama user dan department kalau ada
        $assignedUser = $request->assigned_user_id
            ? User::find($request->assigned_user_id)->name
            : null;

        $assignedDept = $request->assigned_department_id
            ? Department::find($request->assigned_department_id)->name
            : null;

        // catat history
        $action = 'Tiket ditugaskan';
        if ($assignedUser) {
            $action .= ' kepada '.$assignedUser;
        }
        if ($assignedDept) {
            $action .= ' di departemen '.$assignedDept;
        }

        $ticket->histories()->create([
            'user_id' => auth()->id(),
            'action' => $action,
        ]);

        if ($assignedUser = $ticket->assignedUser()->first()) {
            $this->mobileNotifications()->notifyTicketAssigned($ticket->fresh(['status']), $assignedUser);
        }

        return redirect()->back()->with('success', $action.'.');
    }

    public function comment(Request $request, Ticket $ticket)
    {
        abort_unless(TicketAccess::canView($request->user(), $ticket), 403);
        abort_if(\App\Support\Sppd::is($ticket), 404);
        $request->validate([
            'message' => 'required|string',
        ]);

        try {
            $ticket->comments()->create([
                'user_id' => auth()->id(),
                'message' => $request->message,
            ]);

            $ticket->histories()->create([
                'user_id' => auth()->id(),
                'status_id' => $ticket->status_id,
                'action' => 'Komentar ditambahkan',
            ]);

            return redirect()->back()->with('success', 'Komentar berhasil ditambahkan.');
        } catch (\Exception $e) {
            // Bisa log error juga
            \Log::error('Gagal menambahkan komentar: '.$e->getMessage());

            return redirect()->back()->with('error', 'Terjadi kesalahan saat menambahkan komentar.');
        }
    }

    public function approve(Request $request, Ticket $ticket)
    {
        abort_if(\App\Support\Sppd::is($ticket), 404);

        $request->validate([
            'approval_id' => 'required|exists:approvals,id',
            'status' => 'required|in:approved,rejected',
            'note' => 'nullable|string',
        ]);

        $approval = Approval::where('request_id', $ticket->id)->findOrFail($request->approval_id);

        if ((int) $approval->approver_id !== (int) auth()->id() && ! \App\Support\AccountAccess::isAdmin(auth()->user())) {
            abort(403, 'Approval hanya dapat diproses oleh approver terkait.');
        }

        if ((int) $ticket->requester_id === (int) auth()->id() && ! \App\Support\AccountAccess::isAdmin(auth()->user())) {
            return redirect()->back()->with('error', 'User tidak boleh approve request miliknya sendiri.');
        }

        app(SatsetApprovalDecisionService::class)->decide(
            $ticket,
            $approval,
            auth()->user(),
            $request->status,
            $request->note,
            'satset_web'
        );

        return redirect()
            ->route('ticket.show', $ticket)
            ->with('success', 'Persetujuan berhasil dicatat. Anda tetap dapat memantau detail tiket ini.');
    }

    public function syncManagerApproval(
        Request $request,
        Ticket $ticket,
        SatsetPendingApprovalSyncService $approvalSync,
        SatsetInitialApprovalService $initialApproval,
    ) {
        abort_if(\App\Support\Sppd::is($ticket), 404);
        $user = $request->user();
        $canSync = (int) $ticket->requester_id === (int) $user?->id
            || (\App\Support\ProcurementAccess::is($ticket) ? \App\Support\ProcurementAccess::allowed($user) : GaAccess::allowed($user))
            || $ticket->approvals()
                ->where('level', 1)
                ->whereRaw('LOWER(status) = ?', ['pending'])
                ->where('approver_id', $user?->id)
                ->exists();

        abort_unless($canSync, 403, 'Anda tidak berwenang menyinkronkan approver ticket ini.');

        $setup = data_get($ticket->payload, 'manager_approval_setup');
        if (in_array($setup, [SatsetInitialApprovalService::FAILED, SatsetInitialApprovalService::QUEUED], true)) {
            if ($setup === SatsetInitialApprovalService::QUEUED) {
                $initialApproval->resolveQueued($ticket);

                return redirect()->route('ticket.show', $ticket)
                    ->with('success', 'Atasan berhasil disinkronkan. Status tiket diperbarui.');
            }

            $retried = $setup === SatsetInitialApprovalService::FAILED
                && $initialApproval->retryFailedResolution($ticket);

            return redirect()->route('ticket.show', $ticket)
                ->with('success', $retried ? 'Pencarian atasan dari Portal dijadwalkan ulang.' : 'Status pencarian atasan diperbarui.');
        }

        $result = $approvalSync->syncManagerApprover($ticket, $user);
        $approverName = $result['approver']->name ?: $result['approver']->email;
        $message = $result['changed']
            ? "Approval Pending berhasil dialihkan ke {$approverName} sesuai data Portal terbaru."
            : "Approver sudah sesuai data Portal terbaru: {$approverName}.";

        return redirect()->route('ticket.show', $ticket)->with('success', $message);
    }

    public function managerApprovalStatus(Request $request, Ticket $ticket)
    {
        abort_unless(TicketAccess::canView($request->user(), $ticket), 403);
        abort_unless(data_get($ticket->payload, 'request_type') === 'atk_rtk', 404);

        return response()->json([
            'setup' => data_get($ticket->payload, 'manager_approval_setup'),
            'workflow_status' => data_get($ticket->payload, 'workflow_status'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function bumReviewAtkRtk(Request $request, Ticket $ticket)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        abort_if(\App\Support\ProcurementAccess::is($ticket), 404);
        $this->ensureGaOperationAccess();
        $this->ensureAtkRtkManagerApprovalCleared($ticket);

        $data = $request->validate([
            'workflow_status' => 'required|in:STOCK_CHECKED,WAITING_PROCUREMENT,READY_TO_HANDOVER,CANCELLED',
            'approved_qty' => 'nullable|integer|min:0',
            'notes' => 'nullable|string',
        ]);

        $payload = $ticket->payload ?? [];
        $previousStatus = data_get($payload, 'workflow_status') ?: ($ticket->status->name ?? null);
        $payload['workflow_status'] = $data['workflow_status'];
        $payload['approved_qty'] = $data['approved_qty'] ?? data_get($payload, 'quantity');
        $payload['bum_review_notes'] = $data['notes'] ?? null;
        $payload['bum_reviewed_at'] = now()->toDateTimeString();

        $ticket->update(['payload' => $payload]);
        $ticket->histories()->create([
            'user_id' => auth()->id(),
            'action' => 'BUM review ATK/RTK: '.$data['workflow_status'],
        ]);

        $this->mobileNotifications()->notifyTicketStatusChanged($ticket->fresh(['requester', 'status']), auth()->user(), $previousStatus);

        return back()->with('success', 'Review BUM berhasil dicatat.');
    }

    public function replenishAtkRtk(Request $request, Ticket $ticket)
    {
        $this->ensureGaOperationAccess();

        return redirect()->route('bum.transfers')
            ->with('error', 'Pemindahan stok dilakukan melalui menu Transfer Gudang. Silakan pilih barang dan simpan transfer di sana.');
    }

    public function handoverAtkRtk(Request $request, Ticket $ticket, ConsumableStockService $stockService)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        abort_if(\App\Support\ProcurementAccess::is($ticket), 404);
        $this->ensureGaOperationAccess();
        $this->ensureAtkRtkManagerApprovalCleared($ticket);

        $data = $request->validate([
            'item_id' => 'nullable|exists:consumable_items,id',
            'fulfilled_qty' => 'nullable|integer|min:1',
            'received_by' => 'required|string|max:150',
            'handover_evidence_file' => 'required|image|mimes:jpg,jpeg,png,webp|max:10240',
            'notes' => 'nullable|string',
        ]);

        $payload = $ticket->payload ?? [];
        $previousStatus = data_get($payload, 'workflow_status') ?: ($ticket->status->name ?? null);
        $payloadItems = collect(data_get($payload, 'items', []));

        if ($payloadItems->isEmpty()) {
            $approvedQty = (int) (data_get($payload, 'approved_qty') ?: data_get($payload, 'quantity', 0));
            if ((int) $data['fulfilled_qty'] > $approvedQty) {
                return back()->with('error', 'Qty fulfilled tidak boleh melebihi qty approved.');
            }
        }

        try {
            DB::transaction(function () use ($data, $ticket, $stockService, &$payload, $payloadItems) {
                if ($payloadItems->isNotEmpty()) {
                    foreach ($payloadItems as $row) {
                        $item = ConsumableItem::lockForUpdate()->findOrFail((int) data_get($row, 'item_id'));
                        $qty = (int) data_get($row, 'quantity', 0);
                        $stockService->decreaseSmall($item, $qty, 'atk_rtk_request', $ticket->id, 'Handover '.$ticket->ticket_no, auth()->id());
                    }

                    $payload['fulfilled_qty'] = (int) data_get($payload, 'total_quantity', $payloadItems->sum(fn ($row) => (int) data_get($row, 'quantity', 0)));
                    $payload['fulfilled_items'] = $payloadItems->map(fn ($row) => [
                        'item_id' => data_get($row, 'item_id'),
                        'item_name' => data_get($row, 'item_name'),
                        'quantity' => (int) data_get($row, 'quantity', 0),
                        'small_uom' => data_get($row, 'small_uom'),
                    ])->values()->all();
                } else {
                    $item = ConsumableItem::lockForUpdate()->findOrFail($data['item_id']);
                    $stockService->decreaseSmall($item, (int) $data['fulfilled_qty'], 'atk_rtk_request', $ticket->id, 'Handover '.$ticket->ticket_no, auth()->id());
                    $payload['item_id'] = $item->id;
                    $payload['item_name'] = $item->name;
                    $payload['fulfilled_qty'] = $data['fulfilled_qty'];
                }

                $payload['received_by'] = $data['received_by'];
                $payload['handover_notes'] = $data['notes'] ?? null;
                $payload['handover_date'] = now()->toDateString();
                $payload['handover_evidence_uploaded_at'] = now()->toDateTimeString();
                $payload['workflow_status'] = 'HANDED_OVER';
                $closedStatusId = Status::where('name', 'Closed')->value('id');

                $ticket->update(array_filter([
                    'payload' => $payload,
                    'status_id' => $closedStatusId,
                ], fn ($value) => $value !== null));
                $ticket->histories()->create([
                    'user_id' => auth()->id(),
                    'status_id' => $closedStatusId,
                    'action' => 'Barang ATK/RTK diserahkan, stok berkurang, dan tiket ditutup.',
                ]);
            });
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->storeRequestAttachment($request, $ticket, 'handover_evidence_file', 'atk_rtk_handover_evidence');

        $this->mobileNotifications()->notifyTicketStatusChanged($ticket->fresh(['requester', 'status']), auth()->user(), $previousStatus);

        return back()->with('success', 'Handover berhasil dan stock card tercatat.');
    }

    public function updateConsumptionFlow(Request $request, Ticket $ticket)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        abort_unless(data_get($ticket->payload, 'request_type') === 'consumption', 404);
        $this->ensureGaOperationAccess();
        $data = $request->validate([
            'workflow_status' => 'required|in:APPROVED_BY_BUM,ORDERED_TO_VENDOR,RECEIVED,WAITING_ACCOUNTABILITY,REPORTED,CLOSED,CANCELLED',
            'vendor_name' => 'nullable|string|max:150',
            'order_date' => 'nullable|date',
            'estimated_cost' => 'nullable|numeric|min:0',
            'actual_cost' => 'nullable|numeric|min:0',
            'receipt_date' => 'nullable|date',
            'consumption_received_at' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);
        $previousStatus = data_get($ticket->payload, 'workflow_status') ?: ($ticket->status->name ?? null);
        DB::transaction(function () use ($ticket, $data) {
            $locked = Ticket::lockForUpdate()->findOrFail($ticket->id);
            $locked->loadMissing(['approvals', 'histories', 'attachments']);
            if ($locked->approvals->contains(fn ($approval) => strtolower((string) $approval->status) === 'pending') && $data['workflow_status'] !== 'CANCELLED') {
                throw ValidationException::withMessages(['workflow_status' => 'Proses konsumsi belum bisa dilanjutkan karena masih menunggu approval atasan.']);
            }
            $snapshot = app(ConsumptionSlaService::class)->snapshot($locked);
            $payload = array_merge($locked->payload ?? [], array_filter(\Illuminate\Support\Arr::except($data, 'consumption_received_at'), fn ($value) => $value !== null));
            if ($data['workflow_status'] === 'RECEIVED' && !$snapshot['ga']['completed_at']) {
                $receivedAt = !empty($data['consumption_received_at']) ? Carbon::parse($data['consumption_received_at'], 'Asia/Jakarta') : now();
                $start = $snapshot['ga']['started_at'] ? Carbon::parse($snapshot['ga']['started_at']) : $locked->created_at;
                if ($receivedAt->isFuture() || $receivedAt->lessThan($start)) {
                    throw ValidationException::withMessages(['consumption_received_at' => 'Waktu diterima harus setelah approval atasan dan tidak boleh di masa depan.']);
                }
                if ($snapshot['ga']['started_at']) {
                    $payload = ConsumptionSlaService::stamp($payload, 'ga_started_at', Carbon::parse($snapshot['ga']['started_at']));
                }
                $payload = ConsumptionSlaService::stamp($payload, 'received_at', $receivedAt);
                $payload['receipt_date'] ??= $receivedAt->copy()->setTimezone('Asia/Jakarta')->toDateString();
            }
            if ($data['workflow_status'] === 'REPORTED') {
                $received = data_get($payload, 'consumption_sla.received_at') ?: $snapshot['ga']['completed_at'];
                if (!$received) {
                    throw ValidationException::withMessages(['workflow_status' => 'Catat konsumsi diterima (RECEIVED) terlebih dahulu sebelum menyelesaikan pelaporan.']);
                }
                $payload = ConsumptionSlaService::stamp($payload, 'received_at', Carbon::parse($received));
                $payload = ConsumptionSlaService::stamp($payload, 'reported_at');
            }
            if ($data['workflow_status'] === 'CANCELLED') {
                $payload = ConsumptionSlaService::stamp($payload, 'cancelled_at');
            }
            $payload['bum_updated_at'] = now()->toDateTimeString();
            $payload['bum_updated_by'] = auth()->id();
            $payload['bum_officer_name'] = auth()->user()?->name;
            $terminal = in_array($data['workflow_status'], ['CLOSED', 'CANCELLED'], true);
            $statusId = Status::where('name', $terminal ? 'Closed' : 'In Progress')->value('id');
            $locked->update(array_merge(['payload' => $payload, 'resolved_at' => $terminal ? now() : null, 'closed_at' => $terminal ? now() : null], $statusId ? ['status_id' => $statusId] : []));
            $locked->histories()->create(['user_id' => auth()->id(), 'status_id' => $statusId, 'action' => 'Update konsumsi rapat: '.$data['workflow_status']]);
        });
        $this->mobileNotifications()->notifyTicketStatusChanged($ticket->fresh(['requester', 'status']), auth()->user(), $previousStatus);

        return back()->with('success', 'Status konsumsi rapat berhasil diperbarui.');
    }

    public function reopenConsumption(Request $request, Ticket $ticket)
    {
        $this->ensureGaOperationAccess();

        $data = $request->validate([
            'reason' => 'required|string|max:1000',
        ], [
            'reason.required' => 'Alasan membuka kembali tiket wajib diisi.',
        ]);

        if (data_get($ticket->payload, 'request_type') !== 'consumption') {
            abort(404);
        }

        DB::transaction(function () use ($ticket, $data): void {
            $lockedTicket = Ticket::query()->lockForUpdate()->findOrFail($ticket->getKey());
            $workflowStatus = data_get($lockedTicket->payload, 'workflow_status');
            $isClosed = $workflowStatus === 'CLOSED'
                || ($workflowStatus !== 'CANCELLED' && $lockedTicket->status?->name === 'Closed');

            if (! $isClosed) {
                throw ValidationException::withMessages([
                    'reason' => 'Hanya tiket konsumsi yang sudah Closed yang dapat dibuka kembali.',
                ]);
            }

            $openStatusId = Status::where('name', 'Open')->value('id');
            if (! $openStatusId) {
                throw ValidationException::withMessages([
                    'reason' => 'Status Open belum tersedia pada master status.',
                ]);
            }

            $payload = $lockedTicket->payload ?? [];
            $payload = ConsumptionSlaService::reopen($payload);
            $payload['workflow_status'] = 'REOPENED';
            $payload['reopened_at'] = now()->toDateTimeString();
            $payload['reopened_by'] = auth()->id();
            $payload['reopened_by_name'] = auth()->user()?->name;
            $payload['reopen_reason'] = trim($data['reason']);

            $lockedTicket->update([
                'payload' => $payload,
                'status_id' => $openStatusId,
                'resolved_at' => null,
                'closed_at' => null,
            ]);
            $lockedTicket->histories()->create([
                'user_id' => auth()->id(),
                'status_id' => $openStatusId,
                'action' => 'Tiket konsumsi dibuka kembali. Alasan: '.trim($data['reason']),
            ]);
        });

        return back()->with('success', 'Tiket konsumsi berhasil dibuka kembali.');
    }

    public function consumptionForm(Request $request, Ticket $ticket)
    {
        if (data_get($ticket->payload, 'request_type') !== 'consumption') {
            abort(404);
        }

        $workflowStatus = data_get($ticket->payload, 'workflow_status');
        $ticketStatus = $ticket->status?->name;
        $isCompleted = $workflowStatus === 'CLOSED' || in_array($ticketStatus, ['Closed', 'Resolved'], true);

        if (! $isCompleted) {
            return back()->with('error', 'Form permintaan konsumsi baru bisa dibuat setelah proses mencapai tahap akhir.');
        }

        $ticket->loadMissing([
            'requester.division',
            'department.division',
            'assignedDepartment.division',
            'approvals.approver',
            'histories.user',
            'status',
        ]);

        $this->ensureRequesterSignature($ticket);

        $managerApproval = $ticket->approvals
            ->sortBy('level')
            ->first(fn ($approval) => in_array(strtolower((string) $approval->status), ['approved', 'pending'], true))
            ?: $ticket->approvals->sortBy('level')->first();

        $closedHistory = $ticket->histories
            ->sortByDesc('created_at')
            ->first(fn ($history) => Str::contains($history->action ?? '', ['CLOSED', 'Closed', 'ditutup', 'selesai']));

        $view = view('ticket.consumption-form', [
            'ticket' => $ticket,
            'payload' => $ticket->payload ?? [],
            'managerApproval' => $managerApproval,
            'closedHistory' => $closedHistory,
        ]);

        if ($request->boolean('download')) {
            $filename = Str::slug('form-permintaan-konsumsi-'.$ticket->ticket_no).'.html';

            return response($view->render(), 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
        }

        return $view;
    }

    public function atkRtkGoodsIssue(Request $request, Ticket $ticket)
    {
        if (data_get($ticket->payload, 'request_type') !== 'atk_rtk') {
            abort(404);
        }

        $workflowStatus = data_get($ticket->payload, 'workflow_status');
        $ticketStatus = $ticket->status?->name;
        $isCompleted = $workflowStatus === 'HANDED_OVER'
            || in_array($ticketStatus, ['Closed', 'Resolved'], true);

        if (! $isCompleted) {
            return back()->with('error', 'Goods Issue baru bisa dibuat setelah barang ATK/RTK diserahterimakan.');
        }

        if (! AtkRtkGoodsIssue::isBulk($ticket->payload ?? [])) {
            return back()->with('error', 'Goods Issue hanya dibuat untuk permintaan yang mencapai minimal 1 UOM Gudang Besar.');
        }

        $ticket->loadMissing([
            'requester.division',
            'department.division',
            'assignedDepartment.division',
            'approvals.approver',
            'histories.user',
            'status',
        ]);

        $this->ensureRequesterSignature($ticket);

        $issueHistory = $ticket->histories
            ->sortByDesc('created_at')
            ->first(fn ($history) => Str::contains(strtolower((string) $history->action), ['diserahkan', 'handover']));

        $this->ensureAtkRtkGoodsIssueSignatures($ticket, $issueHistory);
        $this->ensureAtkRtkGoodsIssueMetadata($ticket);

        $view = view('ticket.atk-rtk-goods-issue', [
            'ticket' => $ticket,
            'payload' => $ticket->payload ?? [],
            'items' => AtkRtkGoodsIssue::items($ticket->payload ?? []),
            'issueHistory' => $issueHistory,
        ]);

        if ($request->boolean('download')) {
            $filename = Str::slug('goods-issue-'.$ticket->ticket_no).'.html';

            return response($view->render(), 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
        }

        return $view;
    }

    private function ensureAtkRtkGoodsIssueMetadata(Ticket $ticket): void
    {
        if (
            filled(data_get($ticket->payload, 'goods_issue.reservation_no'))
            && filled(data_get($ticket->payload, 'goods_issue.number'))
        ) {
            return;
        }

        $payload = $ticket->payload ?? [];
        $requesterSignature = data_get($payload, 'portal_signatures.requester', []);
        $departmentName = data_get($requesterSignature, 'portal_qr_payload.signer.department')
            ?: data_get($requesterSignature, 'signer.department')
            ?: data_get($payload, 'requester_department')
            ?: data_get($payload, 'requester_position')
            ?: $ticket->requester?->division?->name
            ?: 'UMUM';
        $departmentCode = $ticket->requester?->division?->code;

        if (blank($departmentCode)) {
            $departmentCode = collect(preg_split('/\s+/', Str::ascii((string) $departmentName)))
                ->filter()
                ->map(fn ($word) => Str::upper(Str::substr($word, 0, 1)))
                ->implode('');
        }

        $departmentCode = Str::substr(preg_replace('/[^A-Z0-9]/', '', Str::upper((string) $departmentCode)) ?: 'UMUM', 0, 8);
        $documentDate = Carbon::parse(data_get($payload, 'needed_date') ?: $ticket->created_at ?: now());
        $runningNumber = str_pad((string) $ticket->getKey(), 5, '0', STR_PAD_LEFT);
        $numberSuffix = $departmentCode.'-'.$documentDate->format('Ymd').'-'.$runningNumber;

        $payload['goods_issue'] = array_merge(data_get($payload, 'goods_issue', []), [
            'reservation_no' => 'RSV-'.$numberSuffix,
            'number' => 'GI-'.$numberSuffix,
            'department' => $departmentName,
            'request_date' => $documentDate->toDateString(),
            'request_for' => data_get($payload, 'request_subject') ?: data_get($payload, 'item_type'),
        ]);

        $ticket->update(['payload' => $payload]);
        $ticket->refresh();
    }

    private function ensureAtkRtkGoodsIssueSignatures(Ticket $ticket, ?TicketHistory $issueHistory): void
    {
        $payload = $ticket->payload ?? [];
        $changed = false;
        $signatureService = app(LrtjSpacePortalSignatureService::class);
        $signedAt = data_get($payload, 'handover_date') ?: $issueHistory?->created_at ?: now();

        if (! filled(data_get($payload, 'portal_signatures.issue')) && $issueHistory?->user) {
            $signature = $signatureService->createGoodsIssueSignature($ticket, $issueHistory->user, 'issuer', $signedAt);
            if ($signature) {
                $payload['portal_signatures']['issue'] = $signature;
                $changed = true;
            }
        }

        $receivedBy = trim((string) data_get($payload, 'received_by'));
        $requesterIsReceiver = $ticket->requester
            && ($receivedBy === '' || strcasecmp($receivedBy, (string) $ticket->requester->name) === 0);

        if (! filled(data_get($payload, 'portal_signatures.receive')) && $requesterIsReceiver) {
            $signature = $signatureService->createGoodsIssueSignature($ticket, $ticket->requester, 'receiver', $signedAt);
            if ($signature) {
                $payload['portal_signatures']['receive'] = $signature;
                $changed = true;
            }
        }

        if ($changed) {
            $ticket->update(['payload' => $payload]);
            $ticket->refresh();
        }
    }

    public function uploadConsumptionEvidence(Request $request, Ticket $ticket)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        abort_unless(data_get($ticket->payload, 'request_type') === 'consumption', 404);
        if ((int) $ticket->requester_id !== (int) $request->user()?->id && !GaAccess::allowed($request->user())) {
            abort(403, 'Pertanggungjawaban hanya dapat diupload oleh requester atau tim GA.');
        }
        $request->validate(['accountability_bundle_file' => 'required|file|mimes:pdf,zip,rar|max:20480']);
        $previousStatus = data_get($ticket->payload, 'workflow_status') ?: ($ticket->status->name ?? null);
        DB::transaction(function () use ($ticket, $request) {
            $locked = Ticket::lockForUpdate()->findOrFail($ticket->id);
            $locked->loadMissing(['approvals', 'histories', 'attachments']);
            $snapshot = app(ConsumptionSlaService::class)->snapshot($locked);
            $this->storeRequestAttachment($request, $locked, 'accountability_bundle_file', 'accountability_bundle');
            $payload = $locked->payload ?? [];
            $payload['accountability_submitted_at'] = now()->toDateTimeString();
            if ($snapshot['ga']['completed_at']) {
                $payload = ConsumptionSlaService::stamp($payload, 'received_at', Carbon::parse($snapshot['ga']['completed_at']));
                $payload = ConsumptionSlaService::stamp($payload, 'reported_at');
                if (!in_array(data_get($payload, 'workflow_status'), ['CLOSED', 'CANCELLED'], true)) {
                    $payload['workflow_status'] = 'ACCOUNTABILITY_SUBMITTED';
                }
            }
            $locked->update(['payload' => $payload]);
            $locked->histories()->create(['user_id' => auth()->id(), 'action' => 'Pertanggungjawaban konsumsi rapat diupload.']);
        });
        $this->mobileNotifications()->notifyTicketStatusChanged($ticket->fresh(['requester', 'status']), auth()->user(), $previousStatus);

        return back()->with('success', 'Evidence pertanggungjawaban berhasil diupload.');
    }

    public function followUpGaRequestFinding(Request $request, Ticket $ticket)
    {
        \App\Support\RequesterCancellationPolicy::assertActive($ticket);
        $this->ensureGaOperationAccess();

        if (data_get($ticket->payload, 'request_type') !== 'ga_request_finding') {
            abort(404);
        }

        if (data_get($ticket->payload, 'workflow_status') === 'CLOSED' || $ticket->status?->name === 'Closed') {
            return back()->with('error', 'Tiket yang sudah ditutup tidak dapat ditindaklanjuti kembali.');
        }

        $data = $request->validate([
            'workflow_status' => 'required|in:IN_PROGRESS,CLOSED',
            'follow_up_notes' => 'required|string|max:2000',
            'follow_up_evidence_file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        $previousStatus = data_get($ticket->payload, 'workflow_status') ?: ($ticket->status?->name ?? null);
        $isClosed = $data['workflow_status'] === 'CLOSED';
        $statusName = $isClosed ? 'Closed' : 'In Progress';
        $statusId = Status::query()
            ->whereRaw('LOWER(name) = ?', [strtolower($statusName)])
            ->value('id');

        if (! $statusId) {
            throw ValidationException::withMessages([
                'workflow_status' => "Master status {$statusName} belum tersedia.",
            ]);
        }

        $gaOfficerSignature = null;
        if ($isClosed) {
            $ticket->loadMissing('requester');
            if (! filled(data_get($ticket->payload, 'portal_signatures.requester'))) {
                $this->attachRequesterSignature($ticket, $ticket->requester, true);
                $ticket->refresh();
                $ticket->loadMissing('requester');
            }

            $gaOfficerSignature = app(LrtjSpacePortalSignatureService::class)
                ->createGaRequestFindingSignature($ticket, $request->user(), now(), true);
        }

        $this->storeRequestAttachment(
            $request,
            $ticket,
            'follow_up_evidence_file',
            'ga_follow_up_evidence',
            $request->user()
        );

        $payload = $ticket->payload ?? [];
        $payload['workflow_status'] = $data['workflow_status'];
        $payload['ga_follow_ups'][] = [
            'status' => $data['workflow_status'],
            'notes' => $data['follow_up_notes'],
            'evidence_file_name' => $request->file('follow_up_evidence_file')->getClientOriginalName(),
            'followed_up_at' => now()->toDateTimeString(),
            'followed_up_by' => $request->user()->id,
            'followed_up_by_name' => $request->user()->name,
        ];
        $payload['ga_followed_up_at'] = now()->toDateTimeString();
        $payload['ga_followed_up_by'] = $request->user()->id;
        if ($gaOfficerSignature) {
            $payload['portal_signatures']['ga_officer'] = $gaOfficerSignature;
        }

        $ticket->update([
            'payload' => $payload,
            'status_id' => $statusId,
            'resolved_at' => $isClosed ? now() : null,
            'closed_at' => $isClosed ? now() : null,
        ]);
        $ticket->histories()->create([
            'user_id' => $request->user()->id,
            'status_id' => $statusId,
            'action' => Str::limit(
                ($isClosed ? 'Tiket ditutup oleh tim GA. ' : 'Tindak lanjut tim GA dicatat. ').$data['follow_up_notes'],
                250
            ),
        ]);

        $this->mobileNotifications()->notifyTicketStatusChanged(
            $ticket->fresh(['requester', 'status']),
            $request->user(),
            $previousStatus
        );

        return back()->with(
            'success',
            $isClosed
                ? 'Tindak lanjut dan evidence berhasil disimpan. Tiket telah ditutup.'
                : 'Tindak lanjut dan evidence berhasil disimpan.'
        );
    }

    public function downloadGaRequestFindingReport(Ticket $ticket, GaRequestFindingReportService $reportService)
    {
        if (data_get($ticket->payload, 'request_type') !== 'ga_request_finding') {
            abort(404);
        }

        $user = auth()->user();
        if ((int) $ticket->requester_id !== (int) $user?->id && ! GaAccess::allowed($user)) {
            abort(403, 'Laporan hanya dapat dibuka oleh pelapor atau tim GA.');
        }

        if (data_get($ticket->payload, 'workflow_status') !== 'CLOSED' && $ticket->status?->name !== 'Closed') {
            return back()->with('error', 'Laporan PDF hanya tersedia setelah tiket ditutup.');
        }

        $ticket->loadMissing(['requester', 'status', 'attachments', 'histories.user']);
        $this->ensureGaRequestFindingReportSignatures($ticket);
        $filename = Str::slug('laporan-'.$ticket->ticket_no).'.pdf';

        return response($reportService->make($ticket), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    private function ensureGaRequestFindingReportSignatures(Ticket $ticket): void
    {
        if (! filled(data_get($ticket->payload, 'portal_signatures.requester'))) {
            $this->attachRequesterSignature($ticket, $ticket->requester, true);
            $ticket->refresh();
            $ticket->loadMissing(['requester', 'status', 'attachments', 'histories.user']);
        }

        if (filled(data_get($ticket->payload, 'portal_signatures.ga_officer'))) {
            return;
        }

        $gaOfficerId = data_get($ticket->payload, 'ga_followed_up_by');
        $gaOfficer = $gaOfficerId ? User::find($gaOfficerId) : null;
        if (! $gaOfficer) {
            $gaOfficer = $ticket->histories
                ->sortByDesc('created_at')
                ->first(fn ($history) => $history->user && GaAccess::allowed($history->user))
                ?->user;
        }

        if (! $gaOfficer) {
            throw ValidationException::withMessages([
                'portal_signature' => 'Petugas GA yang menutup tiket tidak ditemukan sehingga QR Portal belum dapat dibuat.',
            ]);
        }

        $signature = app(LrtjSpacePortalSignatureService::class)->createGaRequestFindingSignature(
            $ticket,
            $gaOfficer,
            $ticket->closed_at ?: data_get($ticket->payload, 'ga_followed_up_at'),
            true
        );
        $payload = $ticket->payload ?? [];
        $payload['portal_signatures']['ga_officer'] = $signature;
        $ticket->update(['payload' => $payload]);
        $ticket->refresh();
        $ticket->loadMissing(['requester', 'status', 'attachments', 'histories.user']);
    }

    private function atkRtkSubmissionResponse(Request $request, Ticket $ticket, bool $duplicate, bool $public = false)
    {
        $message = $duplicate
            ? 'Permintaan ATK/RTK sudah tercatat sebelumnya.'
            : 'Permintaan ATK/RTK berhasil disimpan.';
        $message .= match (data_get($ticket->payload, 'manager_approval_setup')) {
            SatsetInitialApprovalService::QUEUED => ' Satset sedang mencari atasan dari Portal.',
            SatsetInitialApprovalService::FAILED => ' Pencarian atasan belum berhasil. Hubungi tim GA dengan nomor tiket ini.',
            default => '',
        };
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'ticket_no' => $ticket->ticket_no,
                'detail_url' => ! $public && (int) $ticket->requester_id === (int) $request->user()->id
                    ? route('ticket.show', $ticket)
                    : null,
            ], $duplicate ? 200 : 201);
        }

        return redirect()->route($public ? 'public.ticket.atk-rtk.create' : 'ticket.atk-rtk.create')
            ->with('success', $message.' Nomor tiket: '.$ticket->ticket_no);
    }

    private function attachRequesterSignature(Ticket $ticket, User $requester, bool $required = false): bool
    {
        $signature = app(LrtjSpacePortalSignatureService::class)->createRequesterSignature($ticket, $requester);
        if (! $signature) {
            if ($required && ! SatsetRequesterPolicy::routesDirectlyToGa($requester->email)) {
                throw ValidationException::withMessages([
                    'portal_signature' => 'QR Portal pemohon belum berhasil dibuat. Pastikan user pemohon aktif di Portal dan konfigurasi signature SatSet sudah benar.',
                ]);
            }

            return false;
        }

        $payload = $ticket->payload ?? [];
        $payload['portal_signatures']['requester'] = $signature;
        $ticket->update(['payload' => $payload]);

        return true;
    }

    private function ensureRequesterSignature(Ticket $ticket): void
    {
        if (filled(data_get($ticket->payload, 'portal_signatures.requester'))) {
            return;
        }

        $requester = $ticket->requester;
        if (! $requester) {
            return;
        }

        $attached = data_get($ticket->payload, 'request_type') === 'atk_rtk'
            ? app(AtkRtkRequesterQr::class)->ensure($ticket)
            : $this->attachRequesterSignature($ticket, $requester);
        if ($attached) {
            $ticket->refresh();
            $ticket->loadMissing([
                'requester.division',
                'department.division',
                'assignedDepartment.division',
                'approvals.approver',
                'histories.user',
                'status',
            ]);
        }
    }

    private function mobileNotifications(): LrtjSpaceMobileNotificationService
    {
        return app(LrtjSpaceMobileNotificationService::class);
    }

    private function ensureAdminAccess(): void
    {
        if (! \App\Support\AccountAccess::isAdmin(auth()->user())) {
            abort(403, 'Aksi ini hanya untuk admin.');
        }
    }

    private function ensureGaOperationAccess(): void
    {
        if (! GaAccess::allowed(auth()->user())) {
            abort(403, 'Aksi operasional GA hanya untuk tim GA.');
        }
    }

    private function ensureAtkRtkManagerApprovalCleared(Ticket $ticket): void
    {
        abort_if(\App\Support\Sppd::is($ticket), 404);
        if (data_get($ticket->payload, 'request_type') !== 'atk_rtk') {
            return;
        }

        $ticket->loadMissing('requester');
        if (
            (bool) data_get($ticket->payload, 'manager_approval_skipped', false)
        ) {
            return;
        }

        $estimatedAmount = (float) data_get($ticket->payload, 'total_estimated_amount', 0);
        $threshold = (float) data_get($ticket->payload, 'approval_threshold', config('bum.atk_rtk_manager_approval_threshold', 100000));

        if ($estimatedAmount < $threshold) {
            return;
        }

        $hasApprovedManagerApproval = $ticket->approvals()
            ->where('level', 1)
            ->where('status', 'approved')
            ->exists();

        if (! $hasApprovedManagerApproval) {
            abort(403, 'Permintaan ATK/RTK di atas threshold harus disetujui atasan sebelum diproses GA.');
        }
    }
}
