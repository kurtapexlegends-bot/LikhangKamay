<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\StockRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccountingLedgerService
{
    public static function normalizeCalendarDate(mixed $rawDate): string
    {
        if (!is_string($rawDate)) {
            return '';
        }

        $trimmed = trim($rawDate);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return '';
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        if (!$parsed || $parsed->format('Y-m-d') !== $trimmed) {
            return '';
        }

        return $trimmed;
    }

    public function getLedgerData(
        User $seller,
        string $tab,
        string $type,
        string $search,
        string $ledgerStatus = 'all',
        string $startDate = '',
        string $endDate = '',
        string $paymentChannel = 'all'
    ): array {
        $startDate = self::normalizeCalendarDate($startDate);
        $endDate = self::normalizeCalendarDate($endDate);

        $financials = $this->buildFinancialSnapshot($seller);
        $channelBreakdown = $this->buildChannelBreakdown($seller, $startDate, $endDate);
        $normalizedChannel = $this->normalizePaymentChannel($paymentChannel);

        if ($tab === 'pending') {
            $pendingQuery = $this->buildLedgerQuery($seller, 'pending', $type, $search, $ledgerStatus, $startDate, $endDate, $normalizedChannel);
            $pendingPaginator = $pendingQuery->paginate(10, ['*'], 'page_pending');
            $serializedPending = $this->enrichAndSerializeLedger($pendingPaginator->getCollection(), $seller, $financials['balance']);
            $pendingPaginator->setCollection(collect($serializedPending));

            $historyPaginator = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10, 1, [
                'path' => route('accounting.index'),
                'pageName' => 'page_history',
                'query' => request()->query()
            ]);
        } else {
            $historyQuery = $this->buildLedgerQuery($seller, 'history', $type, $search, $ledgerStatus, $startDate, $endDate, $normalizedChannel);
            $historyPaginator = $historyQuery->paginate(10, ['*'], 'page_history');
            $serializedHistory = $this->enrichAndSerializeLedger($historyPaginator->getCollection(), $seller, $financials['balance']);
            $historyPaginator->setCollection(collect($serializedHistory));

            $pendingPaginator = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10, 1, [
                'path' => route('accounting.index'),
                'pageName' => 'page_pending',
                'query' => request()->query()
            ]);
        }

        return [
            'pendingRequests' => $pendingPaginator,
            'history' => $historyPaginator,
            'channelBreakdown' => $channelBreakdown,
            'finances' => [
                'baseFunds' => $financials['base_funds'],
                'revenue' => $financials['revenue'],
                'expenses' => $financials['expenses'],
                'balance' => $financials['balance'],
                'payouts' => $financials['payouts'],
                'readyForPayout' => $financials['ready_for_payout'],
                'ordersInProgress' => $financials['orders_in_progress'],
                'heldForDispute' => $financials['held_for_dispute'],
            ],
        ];
    }

    public function buildFinancialSnapshot(User $seller): array
    {
        $userId = $seller->id;
        $isTest = (bool) ($seller->is_test ?? false);

        $orderAgg = Order::where('artisan_id', $userId)
            ->when(!$isTest, fn($q) => $q->where('is_test', \App\Casts\PostgresCompatibleBoolean::dbVal(false)))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN status = 'Completed' THEN seller_net_amount ELSE 0 END), 0) as total_revenue,
                COALESCE(SUM(CASE WHEN status IN ('Pending', 'Accepted', 'Processing', 'Shipped', 'Ready for Pickup') THEN seller_net_amount ELSE 0 END), 0) as orders_in_progress,
                COALESCE(SUM(CASE WHEN status = 'Completed' AND (payment_method IN ('COD', 'POS Cash', 'POS GCash', 'POS Maya') OR order_type = ?) THEN seller_net_amount ELSE 0 END), 0) as cod_revenue
            ", [Order::TYPE_POS_WALKIN])
            ->first();

        $totalRevenue = (float) ($orderAgg->total_revenue ?? 0);
        $ordersInProgress = (float) ($orderAgg->orders_in_progress ?? 0);
        $codRevenue = (float) ($orderAgg->cod_revenue ?? 0);

        $heldForDispute = (float) Order::where('artisan_id', $userId)
            ->when(!$isTest, fn($q) => $q->where('is_test', \App\Casts\PostgresCompatibleBoolean::dbVal(false)))
            ->where('status', 'Completed')
            ->where(function ($query) {
                $query->whereHas('dispute', function ($q) {
                    $q->whereIn('status', ['open', 'escalated', 'under_review']);
                })->orWhere(function ($q) {
                    $q->whereNotNull('return_reason')
                      ->whereNull('replacement_resolved_at')
                      ->where('status', '!=', 'Refunded');
                });
            })
            ->sum('seller_net_amount');

        $stockExpenses = StockRequest::where('user_id', $userId)
            ->whereIn('status', [
                StockRequest::STATUS_ACCOUNTING_APPROVED,
                StockRequest::STATUS_ORDERED,
                StockRequest::STATUS_PARTIALLY_RECEIVED,
                StockRequest::STATUS_RECEIVED,
                StockRequest::STATUS_COMPLETED,
            ])
            ->sum('total_cost');

        $payrollExpenses = Payroll::where('user_id', $userId)
            ->when(!$isTest, fn($q) => $q->where('is_test', \App\Casts\PostgresCompatibleBoolean::dbVal(false)))
            ->where('status', 'Paid')
            ->sum('total_amount');

        $totalPayouts = (float) DB::table('payouts')
            ->where('user_id', $userId)
            ->where('status', 'Completed')
            ->sum('amount');

        $onlineRevenue = max(0.00, $totalRevenue - $codRevenue);

        $baseFunds = (float) ($seller->base_funds ?? 0);
        $totalExpenses = (float) $stockExpenses + (float) $payrollExpenses;
        $currentBalance = $baseFunds + $totalRevenue - $totalExpenses - $totalPayouts;
        $readyForPayout = max(0.00, $onlineRevenue - $totalExpenses - $totalPayouts - $heldForDispute);
        $readyForPayout = min($readyForPayout, max(0.00, $currentBalance));

        return [
            'base_funds' => $baseFunds,
            'revenue' => $totalRevenue,
            'expenses' => $totalExpenses,
            'balance' => $currentBalance,
            'payouts' => $totalPayouts,
            'ready_for_payout' => $readyForPayout,
            'orders_in_progress' => $ordersInProgress,
            'held_for_dispute' => $heldForDispute,
        ];
    }

    private function buildLedgerQuery(
        User $seller,
        string $statusGroup,
        string $typeFilter,
        string $searchQuery,
        string $ledgerStatus = 'all',
        string $startDate = '',
        string $endDate = '',
        string $paymentChannel = 'all'
    ) {
        $hasSearch = !empty($searchQuery);

        $stockQuery = DB::table('stock_requests')
            ->select([
                'stock_requests.id',
                DB::raw("'stock_request' as type"),
                'stock_requests.status',
                'stock_requests.created_at',
                'stock_requests.updated_at',
                'stock_requests.total_cost as amount',
                $hasSearch ? 'users.name as requester_name' : DB::raw("NULL as requester_name"),
                $hasSearch ? 'users.role as requester_role' : DB::raw("NULL as requester_role"),
                $hasSearch ? 'supplies.name as detail_name' : DB::raw("NULL as detail_name"),
                $hasSearch ? 'supplies.category as detail_category' : DB::raw("NULL as detail_category"),
                DB::raw("NULL as order_number"),
                DB::raw("NULL as payment_method"),
                DB::raw("NULL as order_type")
            ])
            ->where('stock_requests.user_id', $seller->id);

        if ($hasSearch) {
            $stockQuery->leftJoin('users', 'stock_requests.requested_by_user_id', '=', 'users.id')
                ->leftJoin('supplies', 'stock_requests.supply_id', '=', 'supplies.id');
        }

        if ($statusGroup === 'pending') {
            $stockQuery->where('stock_requests.status', StockRequest::STATUS_PENDING);
        } else {
            $stockQuery->whereIn('stock_requests.status', [
                StockRequest::STATUS_ACCOUNTING_APPROVED,
                StockRequest::STATUS_ORDERED,
                StockRequest::STATUS_PARTIALLY_RECEIVED,
                StockRequest::STATUS_RECEIVED,
                StockRequest::STATUS_COMPLETED,
                StockRequest::STATUS_REJECTED,
            ]);
        }

        $payrollQuery = DB::table('payrolls')
            ->select([
                'payrolls.id',
                DB::raw("'payroll' as type"),
                'payrolls.status',
                'payrolls.created_at',
                'payrolls.updated_at',
                'payrolls.total_amount as amount',
                $hasSearch ? 'users.name as requester_name' : DB::raw("NULL as requester_name"),
                $hasSearch ? 'users.role as requester_role' : DB::raw("NULL as requester_role"),
                'payrolls.month as detail_name',
                DB::raw("NULL as detail_category"),
                DB::raw("NULL as order_number"),
                DB::raw("NULL as payment_method"),
                DB::raw("NULL as order_type")
            ])
            ->where('payrolls.user_id', $seller->id);

        if ($hasSearch) {
            $payrollQuery->leftJoin('users', 'payrolls.requested_by_user_id', '=', 'users.id');
        }

        if ($statusGroup === 'pending') {
            $payrollQuery->where('payrolls.status', 'Pending');
        } else {
            $payrollQuery->whereIn('payrolls.status', ['Paid', 'Rejected']);
        }

        $salesQuery = null;
        if ($statusGroup === 'history') {
            $salesQuery = DB::table('orders')
                ->select([
                    'orders.id',
                    DB::raw("'sale' as type"),
                    'orders.status',
                    'orders.created_at',
                    'orders.updated_at',
                    'orders.seller_net_amount as amount',
                    'orders.customer_name as requester_name',
                    DB::raw("'buyer' as requester_role"),
                    'orders.payment_method as detail_name',
                    DB::raw("NULL as detail_category"),
                    'orders.order_number',
                    'orders.payment_method',
                    'orders.order_type'
                ])
                ->where('orders.artisan_id', $seller->id)
                ->where('orders.status', 'Completed')
                ->whereNull('orders.deleted_at');

            if ($paymentChannel !== 'all') {
                $this->applyPaymentChannelFilter($salesQuery, $paymentChannel);
            }
        }

        $payoutQuery = DB::table('payouts')
            ->select([
                'payouts.id',
                DB::raw("'payout' as type"),
                'payouts.status',
                'payouts.created_at',
                'payouts.updated_at',
                'payouts.amount as amount',
                DB::raw("NULL as requester_name"),
                DB::raw("NULL as requester_role"),
                'payouts.payout_method as detail_name',
                'payouts.reference_number as detail_category',
                DB::raw("NULL as order_number"),
                DB::raw("NULL as payment_method"),
                DB::raw("NULL as order_type")
            ])
            ->where('payouts.user_id', $seller->id);

        if ($statusGroup === 'pending') {
            $payoutQuery->whereRaw('1 = 0');
        } else {
            $payoutQuery->where('payouts.status', 'Completed');
        }

        if ($paymentChannel !== 'all') {
            $unionQuery = ($typeFilter === 'all' || $typeFilter === 'sale') && $salesQuery
                ? $salesQuery
                : $stockQuery->whereRaw('1 = 0');
        } elseif ($typeFilter !== 'all') {
            if ($typeFilter === 'stock_request') {
                $unionQuery = $stockQuery;
            } elseif ($typeFilter === 'payroll') {
                $unionQuery = $payrollQuery;
            } elseif ($typeFilter === 'sale' && $salesQuery) {
                $unionQuery = $salesQuery;
            } elseif ($typeFilter === 'payout') {
                $unionQuery = $payoutQuery;
            } else {
                $unionQuery = $stockQuery->whereRaw('1 = 0');
            }
        } else {
            if ($salesQuery) {
                $unionQuery = $stockQuery->union($payrollQuery)->union($salesQuery)->union($payoutQuery);
            } else {
                $unionQuery = $stockQuery->union($payrollQuery)->union($payoutQuery);
            }
        }

        $outerQuery = DB::table(DB::raw("({$unionQuery->toSql()}) as union_table"))
            ->mergeBindings($unionQuery);

        if (!empty($searchQuery)) {
            $outerQuery->where(function ($q) use ($searchQuery) {
                $isPgsql = DB::connection()->getDriverName() === 'pgsql';
                $like = $isPgsql ? 'ILIKE' : 'like';
                $term = '%' . $searchQuery . '%';
                if ($isPgsql) {
                    $q->whereRaw('CAST(id AS TEXT) ILIKE ?', [$term]);
                } else {
                    $q->where('id', 'like', $term);
                }
                $q->orWhere('status', $like, $term)
                  ->orWhere('requester_name', $like, $term)
                  ->orWhere('detail_name', $like, $term)
                  ->orWhere('detail_category', $like, $term)
                  ->orWhere('order_number', $like, $term);
            });
        }

        if (!empty($ledgerStatus) && $ledgerStatus !== 'all') {
            if ($ledgerStatus === 'completed') {
                $outerQuery->whereIn('status', ['Completed', 'Paid', 'Accounting Approved', 'Ordered', 'Partially Received', 'Received']);
            } elseif ($ledgerStatus === 'pending') {
                $outerQuery->where('status', 'Pending');
            } elseif ($ledgerStatus === 'failed') {
                $outerQuery->whereIn('status', ['Rejected', 'Failed', 'Cancelled']);
            }
        }

        $normalizedStartDate = self::normalizeCalendarDate($startDate);
        $normalizedEndDate = self::normalizeCalendarDate($endDate);

        if ($normalizedStartDate !== '') {
            $outerQuery->whereDate('created_at', '>=', $normalizedStartDate);
        }

        if ($normalizedEndDate !== '') {
            $outerQuery->whereDate('created_at', '<=', $normalizedEndDate);
        }

        if ($statusGroup === 'pending') {
            $outerQuery->orderBy('created_at', 'desc');
        } else {
            $outerQuery->orderBy(DB::raw("COALESCE(updated_at, created_at)"), 'desc');
        }

        return $outerQuery;
    }

    private function enrichAndSerializeLedger($items, User $seller, float $currentBalance): array
    {
        $items = collect($items);
        $stockRequestIds = $items->where('type', 'stock_request')->pluck('id');
        $payrollIds = $items->where('type', 'payroll')->pluck('id');
        $orderIds = $items->where('type', 'sale')->pluck('id');
        $payoutIds = $items->where('type', 'payout')->pluck('id');

        $hasRevisionsTable = \App\Support\SchemaCapabilities::hasTable('revision_requests');

        $stockRequestRelations = $hasRevisionsTable
            ? ['supply', 'requester:id,name,role', 'user:id,name,role', 'activeRevision.reviewer:id,name']
            : ['supply', 'requester:id,name,role', 'user:id,name,role'];

        $payrollRelations = $hasRevisionsTable
            ? ['items.employee', 'requester:id,name,role', 'user:id,name,role', 'activeRevision.reviewer:id,name']
            : ['items.employee', 'requester:id,name,role', 'user:id,name,role'];

        $stockRequests = $stockRequestIds->isEmpty()
            ? collect()
            : StockRequest::with($stockRequestRelations)
                ->whereIn('id', $stockRequestIds)
                ->get()
                ->keyBy('id');

        $payrolls = $payrollIds->isEmpty()
            ? collect()
            : Payroll::with($payrollRelations)
                ->whereIn('id', $payrollIds)
                ->get()
                ->keyBy('id');

        $orders = $orderIds->isEmpty()
            ? collect()
            : Order::whereIn('id', $orderIds)
                ->get()
                ->keyBy('id');

        $payouts = $payoutIds->isEmpty()
            ? collect()
            : DB::table('payouts')
                ->whereIn('id', $payoutIds)
                ->get()
                ->keyBy('id');

        return $items->map(function ($item) use ($stockRequests, $payrolls, $orders, $payouts, $seller, $currentBalance) {
            if ($item->type === 'stock_request') {
                $model = $stockRequests->get($item->id);
                return $model ? $this->serializeStockRequest($model, $currentBalance) : null;
            } elseif ($item->type === 'payroll') {
                $model = $payrolls->get($item->id);
                return $model ? $this->serializePayroll($model, $seller, $currentBalance) : null;
            } elseif ($item->type === 'sale') {
                $model = $orders->get($item->id);
                return $model ? $this->serializeOrder($model) : null;
            } elseif ($item->type === 'payout') {
                $model = $payouts->get($item->id);
                return $model ? $this->serializePayout($model) : null;
            }
            return null;
        })->filter()->values()->all();
    }

    private function serializeStockRequest(StockRequest $request, float $currentBalance): array
    {
        $request->loadMissing(['supply', 'requester', 'user']);

        $supply = $request->supply;
        $requester = $this->resolveRequester($request);
        $amount = (float) $request->total_cost;

        return [
            'id' => $request->id,
            'type' => 'procurement',
            'status' => $request->status,
            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
            'rejection_reason' => $request->rejection_reason,
            'active_revision' => $request->formatActiveRevisionForFrontend(),
            'amount' => $amount,
            'quantity' => (int) $request->quantity,
            'needed_by_date' => $request->needed_by_date ? (is_string($request->needed_by_date) ? substr($request->needed_by_date, 0, 10) : $request->needed_by_date->format('Y-m-d')) : null,
            'urgency_level' => $request->urgency_level ?? StockRequest::URGENCY_ROUTINE,
            'notes' => $request->notes,
            'requester' => $this->serializeRequester($requester),
            'activity' => $this->buildActivitySummary(
                $request->status,
                $request->created_at?->toIso8601String(),
                null,
                $request->updated_at?->toIso8601String()
            ),
            'supply' => [
                'id' => $supply?->id,
                'name' => $supply?->name,
                'category' => $supply?->category,
                'supplier' => $supply?->supplier,
                'unit' => $supply?->unit,
                'current_stock' => (int) ($supply?->quantity ?? 0),
                'min_stock' => (int) ($supply?->min_stock ?? 0),
                'max_stock' => (int) ($supply?->max_stock ?? 0),
                'available_capacity' => $supply ? (int) $supply->getAvailableCapacity() : 0,
                'unit_cost' => (float) ($supply?->unit_cost ?? 0),
            ],
            'fund_snapshot' => [
                'available_balance' => $currentBalance,
                'remaining_balance' => $currentBalance - $amount,
            ],
        ];
    }

    private function serializePayroll(Payroll $payroll, User $seller, float $currentBalance): array
    {
        $payroll->loadMissing(['items.employee', 'requester', 'user']);

        $workingDays = max((int) ($seller->payroll_working_days ?? 22), 1);
        $requester = $this->resolveRequester($payroll);
        $amount = (float) $payroll->total_amount;

        return [
            'id' => $payroll->id,
            'type' => 'payroll',
            'month' => $payroll->month,
            'status' => $payroll->status,
            'created_at' => $payroll->created_at?->toIso8601String(),
            'updated_at' => $payroll->updated_at?->toIso8601String(),
            'submitted_at' => $payroll->submitted_at?->toIso8601String(),
            'rejection_reason' => $payroll->rejection_reason,
            'active_revision' => $payroll->formatActiveRevisionForFrontend(),
            'employee_count' => (int) $payroll->employee_count,
            'amount' => $amount,
            'requester' => $this->serializeRequester($requester),
            'activity' => $this->buildActivitySummary(
                $payroll->status,
                $payroll->created_at?->toIso8601String(),
                $payroll->submitted_at?->toIso8601String(),
                $payroll->updated_at?->toIso8601String()
            ),
            'fund_snapshot' => [
                'available_balance' => $currentBalance,
                'remaining_balance' => $currentBalance - $amount,
            ],
            'statutory_summary' => [
                'gross_pay' => (float) $payroll->items->sum(fn ($i) => (float) ($i->gross_pay ?? $i->base_salary)),
                'total_deductions' => (float) $payroll->items->sum('deductions'),
                'sss_ee' => (float) $payroll->items->sum('sss_ee'),
                'sss_er' => (float) $payroll->items->sum('sss_er'),
                'philhealth_ee' => (float) $payroll->items->sum('philhealth_ee'),
                'philhealth_er' => (float) $payroll->items->sum('philhealth_er'),
                'pagibig_ee' => (float) $payroll->items->sum('pagibig_ee'),
                'pagibig_er' => (float) $payroll->items->sum('pagibig_er'),
                'withholding_tax' => (float) $payroll->items->sum('withholding_tax'),
                'total_statutory_ee' => (float) ($payroll->items->sum('sss_ee') + $payroll->items->sum('philhealth_ee') + $payroll->items->sum('pagibig_ee')),
                'total_employer_contributions' => (float) ($payroll->items->sum('sss_er') + $payroll->items->sum('philhealth_er') + $payroll->items->sum('pagibig_er')),
            ],
            'line_items' => $payroll->items->map(function (PayrollItem $item) use ($workingDays) {
                $dailyRate = $workingDays > 0 ? ((float) $item->base_salary / $workingDays) : 0;
                $hourlyRate = $dailyRate / 8;
                $statutoryEe = (float) (($item->sss_ee ?? 0) + ($item->philhealth_ee ?? 0) + ($item->pagibig_ee ?? 0) + ($item->withholding_tax ?? 0));
                $absenceDeduction = round((float) $item->absences_days * $dailyRate, 2);
                $undertimeDeduction = round((float) $item->undertime_hours * $hourlyRate, 2);
                $totalDeductions = (float) ($item->deductions ?? ($absenceDeduction + $undertimeDeduction + $statutoryEe));

                return [
                    'id' => $item->id,
                    'employee_name' => $item->employee?->name ?? "Employee #{$item->employee_id}",
                    'base_salary' => (float) $item->base_salary,
                    'days_worked' => (float) $item->days_worked,
                    'absences_days' => (float) $item->absences_days,
                    'absence_deduction' => $absenceDeduction,
                    'undertime_hours' => (float) $item->undertime_hours,
                    'undertime_deduction' => $undertimeDeduction,
                    'overtime_hours' => (float) $item->overtime_hours,
                    'overtime_pay' => (float) $item->overtime_pay,
                    'gross_pay' => (float) ($item->gross_pay ?? $item->base_salary),
                    'taxable_income' => $item->taxable_income !== null ? (float) $item->taxable_income : null,
                    'sss_ee' => (float) ($item->sss_ee ?? 0),
                    'sss_er' => (float) ($item->sss_er ?? 0),
                    'philhealth_ee' => (float) ($item->philhealth_ee ?? 0),
                    'philhealth_er' => (float) ($item->philhealth_er ?? 0),
                    'pagibig_ee' => (float) ($item->pagibig_ee ?? 0),
                    'pagibig_er' => (float) ($item->pagibig_er ?? 0),
                    'withholding_tax' => (float) ($item->withholding_tax ?? 0),
                    'total_statutory_ee' => (float) (($item->sss_ee ?? 0) + ($item->philhealth_ee ?? 0) + ($item->pagibig_ee ?? 0)),
                    'total_employer_contributions' => (float) (($item->sss_er ?? 0) + ($item->philhealth_er ?? 0) + ($item->pagibig_er ?? 0)),
                    'deductions' => $totalDeductions,
                    'net_pay' => (float) $item->net_pay,
                ];
            })->values()->all(),
        ];
    }

    private function serializeOrder(Order $order): array
    {
        return [
            'id' => $order->id,
            'type' => 'sale',
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
            'payment_method' => $order->payment_method,
            'status' => $order->status,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'amount' => (float) $order->seller_net_amount,
            'requester' => [
                'name' => $order->customer_name,
                'role' => 'buyer',
            ],
            'financials' => [
                'gross_sales' => (float) $order->merchandise_subtotal,
                'shipping_fee' => (float) $order->shipping_fee_amount,
                'platform_fee' => (float) $order->platform_commission_amount,
                'convenience_fee' => (float) $order->convenience_fee_amount,
                'net_payout' => (float) $order->seller_net_amount,
                'total_charged' => (float) $order->total_amount,
                'payment_method' => $order->payment_method,
                'order_type' => $order->order_type,
            ],
            'activity' => [
                'requested_at' => $order->created_at?->toIso8601String(),
                'submitted_at' => $order->created_at?->toIso8601String(),
                'last_reviewed_at' => $order->updated_at?->toIso8601String(),
            ]
        ];
    }

    private function normalizePaymentChannel(?string $channel): string
    {
        $allowed = ['all', 'online_all', 'online_gcash', 'online_maya', 'online_cod', 'pos_all', 'pos_cash', 'pos_gcash', 'pos_maya'];
        $clean = trim((string) $channel);

        return in_array($clean, $allowed, true) ? $clean : 'all';
    }

    private function applyPaymentChannelFilter($query, string $channel): void
    {
        $posMethods = ['POS Cash', 'POS GCash', 'POS Maya'];

        match ($channel) {
            'online_all' => $query
                ->where(fn ($q) => $q->whereNull('orders.order_type')->orWhere('orders.order_type', '!=', Order::TYPE_POS_WALKIN))
                ->whereNotIn('orders.payment_method', $posMethods),
            'online_gcash' => $query
                ->where(fn ($q) => $q->whereNull('orders.order_type')->orWhere('orders.order_type', '!=', Order::TYPE_POS_WALKIN))
                ->whereIn('orders.payment_method', ['GCash', 'GCash (PayMongo)']),
            'online_maya' => $query
                ->where(fn ($q) => $q->whereNull('orders.order_type')->orWhere('orders.order_type', '!=', Order::TYPE_POS_WALKIN))
                ->whereIn('orders.payment_method', ['Maya', 'Maya (PayMongo)']),
            'online_cod' => $query
                ->where(fn ($q) => $q->whereNull('orders.order_type')->orWhere('orders.order_type', '!=', Order::TYPE_POS_WALKIN))
                ->where('orders.payment_method', 'COD'),
            'pos_all' => $query->where(fn ($q) => $q
                ->where('orders.order_type', Order::TYPE_POS_WALKIN)
                ->orWhereIn('orders.payment_method', $posMethods)),
            'pos_cash' => $query->where('orders.payment_method', 'POS Cash'),
            'pos_gcash' => $query->where('orders.payment_method', 'POS GCash'),
            'pos_maya' => $query->where('orders.payment_method', 'POS Maya'),
            default => null,
        };
    }

    private function buildChannelBreakdown(User $seller, string $startDate = '', string $endDate = ''): array
    {
        $isTest = (bool) ($seller->is_test ?? false);
        $normalizedStartDate = self::normalizeCalendarDate($startDate);
        $normalizedEndDate = self::normalizeCalendarDate($endDate);

        $rows = Order::query()
            ->where('artisan_id', $seller->id)
            ->when(!$isTest, fn ($q) => $q->where('is_test', \App\Casts\PostgresCompatibleBoolean::dbVal(false)))
            ->where('status', Order::STATUS_COMPLETED)
            ->when($normalizedStartDate !== '', fn ($q) => $q->whereDate('created_at', '>=', $normalizedStartDate))
            ->when($normalizedEndDate !== '', fn ($q) => $q->whereDate('created_at', '<=', $normalizedEndDate))
            ->selectRaw('order_type, payment_method, COUNT(*) as order_count, COALESCE(SUM(merchandise_subtotal), 0) as gross_sales, COALESCE(SUM(seller_net_amount), 0) as net_sales')
            ->groupBy('order_type', 'payment_method')
            ->get();

        $channels = [
            'all' => ['key' => 'all', 'label' => 'All Channels', 'group' => 'summary', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'online_all' => ['key' => 'online_all', 'label' => 'Online Store Total', 'group' => 'online', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'online_gcash' => ['key' => 'online_gcash', 'label' => 'System GCash', 'group' => 'online', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'online_maya' => ['key' => 'online_maya', 'label' => 'System Maya', 'group' => 'online', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'online_cod' => ['key' => 'online_cod', 'label' => 'System COD', 'group' => 'online', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'pos_all' => ['key' => 'pos_all', 'label' => 'Walk-In POS Total', 'group' => 'pos', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'pos_cash' => ['key' => 'pos_cash', 'label' => 'POS Cash', 'group' => 'pos', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'pos_gcash' => ['key' => 'pos_gcash', 'label' => 'POS GCash', 'group' => 'pos', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
            'pos_maya' => ['key' => 'pos_maya', 'label' => 'POS Maya', 'group' => 'pos', 'count' => 0, 'gross' => 0.0, 'net' => 0.0],
        ];

        $addTo = function (string $key, int $count, float $gross, float $net) use (&$channels): void {
            $channels[$key]['count'] += $count;
            $channels[$key]['gross'] = round($channels[$key]['gross'] + $gross, 2);
            $channels[$key]['net'] = round($channels[$key]['net'] + $net, 2);
        };

        foreach ($rows as $row) {
            $count = (int) $row->order_count;
            $gross = (float) $row->gross_sales;
            $net = (float) $row->net_sales;
            $method = (string) ($row->payment_method ?? '');
            $isPos = ($row->order_type === Order::TYPE_POS_WALKIN) || in_array($method, ['POS Cash', 'POS GCash', 'POS Maya'], true);

            $addTo('all', $count, $gross, $net);

            if ($isPos) {
                $addTo('pos_all', $count, $gross, $net);
                if ($method === 'POS Cash') {
                    $addTo('pos_cash', $count, $gross, $net);
                } elseif ($method === 'POS GCash') {
                    $addTo('pos_gcash', $count, $gross, $net);
                } elseif ($method === 'POS Maya') {
                    $addTo('pos_maya', $count, $gross, $net);
                }
            } else {
                $addTo('online_all', $count, $gross, $net);
                if (in_array($method, ['GCash', 'GCash (PayMongo)'], true)) {
                    $addTo('online_gcash', $count, $gross, $net);
                } elseif (in_array($method, ['Maya', 'Maya (PayMongo)'], true)) {
                    $addTo('online_maya', $count, $gross, $net);
                } elseif ($method === 'COD') {
                    $addTo('online_cod', $count, $gross, $net);
                }
            }
        }

        return $channels;
    }

    private function serializePayout(object $payout): array
    {
        $createdAtStr = $payout->created_at ? \Illuminate\Support\Carbon::parse($payout->created_at)->toIso8601String() : null;
        $updatedAtStr = $payout->updated_at ? \Illuminate\Support\Carbon::parse($payout->updated_at)->toIso8601String() : null;

        return [
            'id' => $payout->id,
            'type' => 'payout',
            'status' => $payout->status,
            'created_at' => $createdAtStr,
            'updated_at' => $updatedAtStr,
            'amount' => (float) $payout->amount,
            'requester' => [
                'name' => 'System Admin',
                'role' => 'super_admin',
            ],
            'detail_name' => $payout->payout_method,
            'detail_category' => $payout->reference_number,
            'financials' => [
                'gross_sales' => 0.00,
                'shipping_fee' => 0.00,
                'platform_fee' => 0.00,
                'convenience_fee' => 0.00,
                'net_payout' => -((float) $payout->amount),
                'total_charged' => -((float) $payout->amount),
                'payout_method' => $payout->payout_method,
                'account_name' => $payout->payout_account_name,
                'account_number' => $payout->payout_account_number,
                'reference_number' => $payout->reference_number,
            ],
            'activity' => [
                'requested_at' => $createdAtStr,
                'submitted_at' => $createdAtStr,
                'last_reviewed_at' => $updatedAtStr,
            ]
        ];
    }

    private function resolveRequester(object $record): ?User
    {
        return $record->requester ?? $record->user ?? null;
    }

    private function serializeRequester(?User $requester): ?array
    {
        if (!$requester) {
            return null;
        }

        return [
            'id' => $requester->id,
            'name' => $requester->name,
            'role' => $requester->role,
        ];
    }

    private function buildActivitySummary(?string $status, ?string $createdAt, ?string $submittedAt, ?string $updatedAt): array
    {
        $normalizedStatus = strtolower((string) $status);
        $isResolved = in_array($normalizedStatus, ['paid', 'completed', 'accounting_approved', 'ordered', 'received', 'partially_received', 'rejected'], true);

        return [
            'requested_at' => $createdAt,
            'submitted_at' => $submittedAt,
            'last_reviewed_at' => $isResolved ? $updatedAt : null,
        ];
    }

    public function getExportData(User $seller): array
    {
        $financials = $this->buildFinancialSnapshot($seller);

        $pendingRelease = StockRequest::with(['supply', 'requester:id,name,role', 'user:id,name,role'])
            ->where('user_id', $seller->id)
            ->where('status', StockRequest::STATUS_PENDING)
            ->latest()
            ->get();

        $releasedHistory = StockRequest::with(['supply', 'requester:id,name,role', 'user:id,name,role'])
            ->where('user_id', $seller->id)
            ->whereIn('status', [
                StockRequest::STATUS_ACCOUNTING_APPROVED,
                StockRequest::STATUS_ORDERED,
                StockRequest::STATUS_PARTIALLY_RECEIVED,
                StockRequest::STATUS_RECEIVED,
                StockRequest::STATUS_COMPLETED,
                StockRequest::STATUS_REJECTED,
            ])
            ->latest()
            ->take(50)
            ->get();

        $pendingPayrolls = Payroll::with(['requester:id,name,role', 'user:id,name,role', 'items'])
            ->where('user_id', $seller->id)
            ->where('status', 'Pending')
            ->latest()
            ->get();

        $payrollHistory = Payroll::with(['requester:id,name,role', 'user:id,name,role', 'items'])
            ->where('user_id', $seller->id)
            ->whereIn('status', ['Paid', 'Rejected'])
            ->latest()
            ->take(50)
            ->get();

        return [
            'financials' => $financials,
            'pendingRelease' => $pendingRelease,
            'releasedHistory' => $releasedHistory,
            'pendingPayrolls' => $pendingPayrolls,
            'payrollHistory' => $payrollHistory,
        ];
    }

    /**
     * Build financial overview for procurement & inventory module.
     */
    public function getProcurementFinancialSummary(int $sellerId, $actor): array
    {
        $currentMonth = \Carbon\Carbon::now()->format('F Y');
        $canViewPayrollData = method_exists($actor, 'canViewSellerPayrollData') ? $actor->canViewSellerPayrollData() : true;

        $revenue = (float) Order::where('artisan_id', $sellerId)
            ->where('status', 'Completed')
            ->sum('total_amount');

        $payrollExpenses = $canViewPayrollData
            ? (float) Payroll::where('user_id', $sellerId)->where('status', 'Paid')->sum('total_amount')
            : 0.0;

        $payrollExists = $canViewPayrollData
            ? Payroll::where('user_id', $sellerId)
                ->where('month', $currentMonth)
                ->exists()
            : false;

        $monthlyPayroll = $canViewPayrollData
            ? (float) \App\Models\Employee::where('user_id', $sellerId)
                ->where('status', 'Active')
                ->sum('salary')
            : 0.0;

        $recentPayrolls = $canViewPayrollData
            ? Payroll::where('user_id', $sellerId)
                ->latest()
                ->take(10)
                ->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'description' => 'Staff Payroll - ' . $p->month,
                    'category' => 'Payroll',
                    'date' => $p->created_at->format('M d, Y'),
                    'amount' => $p->total_amount,
                    'type' => 'expense'
                ])
            : collect();

        $pendingRequests = StockRequest::with('supply')
            ->where('user_id', $sellerId)
            ->where('status', StockRequest::STATUS_PENDING) 
            ->latest()
            ->get();

        $stockExpenses = (float) StockRequest::where('user_id', $sellerId)
            ->whereIn('status', [
                StockRequest::STATUS_ACCOUNTING_APPROVED,
                StockRequest::STATUS_ORDERED,
                StockRequest::STATUS_RECEIVED,
                StockRequest::STATUS_COMPLETED
            ])
            ->sum('total_cost');

        $expenses = $stockExpenses + $payrollExpenses;

        return [
            'balance' => $revenue - $expenses,
            'revenue' => $revenue,
            'expenses' => $expenses,
            'net_income' => $revenue - $expenses,
            'payroll_due' => $canViewPayrollData && !$payrollExists ? $monthlyPayroll : null,
            'is_paid' => $payrollExists,
            'month' => $currentMonth,
            'transactions' => $recentPayrolls->values()->all(),
            'requests' => $pendingRequests
        ];
    }

    /**
     * Pre-aggregate and format financial ledger metrics for all approved artisans for admin payouts.
     */
    public function getArtisansPayoutLedgerSummary(): \Illuminate\Support\Collection
    {
        $artisanUsers = User::where('role', 'artisan')
            ->where('artisan_status', 'approved')
            ->orderBy('shop_name', 'asc')
            ->get();

        $artisanIds = $artisanUsers->pluck('id')->all();

        $completedSalesAggregates = Order::whereIn('artisan_id', $artisanIds)
            ->where('status', 'Completed')
            ->selectRaw('artisan_id, SUM(merchandise_subtotal) as gross_sales, SUM(platform_commission_amount) as platform_fees, SUM(seller_net_amount) as net_sales')
            ->groupBy('artisan_id')
            ->get()
            ->keyBy('artisan_id');

        $codSalesAggregates = Order::whereIn('artisan_id', $artisanIds)
            ->where('status', 'Completed')
            ->where(function ($q) {
                $q->whereIn('payment_method', ['COD', 'POS Cash', 'POS GCash', 'POS Maya'])
                    ->orWhere('order_type', Order::TYPE_POS_WALKIN);
            })
            ->selectRaw('artisan_id, SUM(seller_net_amount) as cod_sales')
            ->groupBy('artisan_id')
            ->get()
            ->keyBy('artisan_id');

        $stockExpenseAggregates = DB::table('stock_requests')
            ->whereIn('user_id', $artisanIds)
            ->whereIn('status', [
                StockRequest::STATUS_ACCOUNTING_APPROVED,
                StockRequest::STATUS_ORDERED,
                StockRequest::STATUS_PARTIALLY_RECEIVED,
                StockRequest::STATUS_RECEIVED,
                StockRequest::STATUS_COMPLETED,
            ])
            ->selectRaw('user_id, SUM(total_cost) as total_stock_expenses')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $payrollExpenseAggregates = DB::table('payrolls')
            ->whereIn('user_id', $artisanIds)
            ->where('status', 'Paid')
            ->selectRaw('user_id, SUM(total_amount) as total_payroll_expenses')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $payoutAggregates = DB::table('payouts')
            ->whereIn('user_id', $artisanIds)
            ->where('status', 'Completed')
            ->selectRaw('user_id, SUM(amount) as total_payouts')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $disputeHoldAggregates = Order::whereIn('artisan_id', $artisanIds)
            ->where('status', 'Completed')
            ->where(function ($query) {
                $query->whereHas('dispute', function ($q) {
                    $q->whereIn('status', ['open', 'escalated', 'under_review']);
                })->orWhere(function ($q) {
                    $q->whereNotNull('return_reason')
                      ->whereNull('replacement_resolved_at')
                      ->where('status', '!=', 'Refunded');
                });
            })
            ->selectRaw('artisan_id, SUM(seller_net_amount) as total_held')
            ->groupBy('artisan_id')
            ->get()
            ->keyBy('artisan_id');

        $ordersInProgressAggregates = Order::whereIn('artisan_id', $artisanIds)
            ->whereIn('status', ['Pending', 'Accepted', 'Processing', 'Shipped', 'Ready for Pickup'])
            ->selectRaw('artisan_id, SUM(seller_net_amount) as total_in_progress')
            ->groupBy('artisan_id')
            ->get()
            ->keyBy('artisan_id');

        $recentOrdersGrouped = Order::whereIn('artisan_id', $artisanIds)
            ->where('status', 'Completed')
            ->select('id', 'artisan_id', 'order_number', 'customer_name', 'merchandise_subtotal', 'platform_commission_amount', 'seller_net_amount', 'created_at')
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('artisan_id');

        return $artisanUsers->map(function ($user) use (
            $completedSalesAggregates,
            $codSalesAggregates,
            $stockExpenseAggregates,
            $payrollExpenseAggregates,
            $payoutAggregates,
            $disputeHoldAggregates,
            $ordersInProgressAggregates,
            $recentOrdersGrouped
        ) {
            $sales = $completedSalesAggregates->get($user->id);
            $grossSales = (float) ($sales?->gross_sales ?? 0);
            $platformFees = (float) ($sales?->platform_fees ?? 0);
            $netSales = (float) ($sales?->net_sales ?? 0);

            $codSales = (float) ($codSalesAggregates->get($user->id)?->cod_sales ?? 0);
            $onlineSales = max(0.00, $netSales - $codSales);

            $stockExpenses = (float) ($stockExpenseAggregates->get($user->id)?->total_stock_expenses ?? 0);
            $payrollExpenses = (float) ($payrollExpenseAggregates->get($user->id)?->total_payroll_expenses ?? 0);
            $totalExpenses = $stockExpenses + $payrollExpenses;

            $payouts = (float) ($payoutAggregates->get($user->id)?->total_payouts ?? 0);
            $heldForDispute = (float) ($disputeHoldAggregates->get($user->id)?->total_held ?? 0);
            $ordersInProgress = (float) ($ordersInProgressAggregates->get($user->id)?->total_in_progress ?? 0);

            $baseFunds = (float) ($user->base_funds ?? 0);
            $currentBalance = $baseFunds + $netSales - $totalExpenses - $payouts;
            $readyForPayout = max(0.00, $onlineSales - $totalExpenses - $payouts - $heldForDispute);
            $readyForPayout = min($readyForPayout, max(0.00, $currentBalance));

            $recentOrders = ($recentOrdersGrouped->get($user->id) ?? collect())
                ->take(10)
                ->map(fn($o) => [
                    'id' => $o->id,
                    'order_number' => $o->order_number,
                    'customer_name' => $o->customer_name,
                    'gross' => (float) $o->merchandise_subtotal,
                    'fee' => (float) $o->platform_commission_amount,
                    'net' => (float) $o->seller_net_amount,
                    'date' => $o->created_at?->format('M d, Y') ?? 'N/A',
                ])
                ->values();

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'premium_tier' => $user->premium_tier,
                'avatar' => $user->avatar,
                'avatar_url' => $user->avatar_url,
                'updated_at' => $user->updated_at?->toIso8601String(),
                'shop_name' => $user->shop_name,
                'shop_slug' => $user->shop_slug,
                'payout_method' => $user->payout_method ?? 'GCash',
                'payout_account_name' => $user->payout_account_name ?? '',
                'payout_account_number' => $user->payout_account_number ?? '',
                'has_payout_account' => !empty($user->payout_account_number),
                'balance' => $readyForPayout,
                'ready_for_payout' => $readyForPayout,
                'ledger_balance' => $currentBalance,
                'gross_sales' => $grossSales,
                'platform_fees' => $platformFees,
                'net_sales' => $netSales,
                'payouts' => $payouts,
                'orders_in_progress' => $ordersInProgress,
                'held_for_dispute' => $heldForDispute,
                'recent_orders' => $recentOrders,
            ];
        });
    }
}
