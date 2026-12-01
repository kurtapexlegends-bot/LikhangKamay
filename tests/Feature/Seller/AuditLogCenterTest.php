<?php

namespace Tests\Feature\Seller;

use App\Models\Employee;
use App\Models\Payroll;
use App\Models\SellerActivityLog;
use App\Models\StaffAttendanceSession;
use App\Models\StaffAccessAudit;
use App\Models\StockRequest;
use App\Models\SubscriptionTransaction;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuditLogCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_seller_owner_can_view_aggregated_audit_log_center(): void
    {
        $seller = User::factory()->artisanApproved()->create([
            'shop_name' => 'Clay Ledger',
        ]);

        $staffUser = User::factory()->staff($seller)->create([
            'name' => 'Lia Staff',
            'email_verified_at' => now(),
        ]);

        $employee = Employee::create([
            'user_id' => $seller->id,
            'name' => 'Lia Staff',
            'role' => 'HR',
            'salary' => 18000,
            'status' => 'Active',
            'join_date' => now(),
        ]);

        StaffAccessAudit::create([
            'seller_owner_id' => $seller->id,
            'actor_user_id' => $seller->id,
            'staff_user_id' => $staffUser->id,
            'employee_id' => $employee->id,
            'event' => 'login_created',
            'summary' => 'Owner created seller portal access for Lia Staff.',
            'details' => [
                'changes' => [
                    'Created seller portal login',
                ],
            ],
            'created_at' => now()->subMinutes(4),
            'updated_at' => now()->subMinutes(4),
        ]);

        Payroll::create([
            'user_id' => $seller->id,
            'requested_by_user_id' => $seller->id,
            'month' => 'April 2026',
            'total_amount' => 15500,
            'employee_count' => 1,
            'status' => 'Pending',
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ]);

        $supply = Supply::create([
            'user_id' => $seller->id,
            'name' => 'Stoneware Clay',
            'category' => 'Clay',
            'quantity' => 20,
            'unit' => 'kg',
            'unit_cost' => 95,
            'supplier' => 'North Supplier',
            'min_stock' => 5,
            'max_stock' => 100,
        ]);

        StockRequest::create([
            'user_id' => $seller->id,
            'requested_by_user_id' => $seller->id,
            'supply_id' => $supply->id,
            'quantity' => 10,
            'total_cost' => 950,
            'status' => StockRequest::STATUS_ACCOUNTING_APPROVED,
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        SubscriptionTransaction::create([
            'user_id' => $seller->id,
            'from_plan' => 'free',
            'to_plan' => 'premium',
            'amount' => 199,
            'currency' => 'PHP',
            'status' => SubscriptionTransaction::STATUS_PAID,
            'reference_number' => 'SUB-TEST-100',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        SellerActivityLog::create([
            'seller_owner_id' => $seller->id,
            'actor_user_id' => $seller->id,
            'actor_type' => 'owner',
            'category' => 'operations',
            'module' => 'products',
            'event_type' => 'product_created',
            'severity' => 'success',
            'status' => 'active',
            'title' => 'Product Created',
            'summary' => 'Sand Vase was added to the catalog.',
            'subject_type' => \App\Models\Product::class,
            'subject_id' => 99,
            'subject_label' => 'Sand Vase',
            'reference' => 'SKU-TEST-001',
            'amount_label' => 'PHP 499.00',
            'details' => [
                'before' => null,
                'after' => [
                    'status' => 'Active',
                ],
                'lines' => [
                    'Saved with requested status',
                ],
            ],
            'target_url' => route('products.index'),
            'target_label' => 'Open Products',
            'occurred_at' => now()->subSeconds(30),
        ]);

        \App\Models\CapitalAdjustment::create([
            'user_id' => $seller->id,
            'adjusted_by_user_id' => $seller->id,
            'previous_amount' => 10000,
            'new_amount' => 20000,
            'memo' => 'Starting balance manually adjusted via accounting panel.',
            'created_at' => now()->subSeconds(15),
            'updated_at' => now()->subSeconds(15),
        ]);

        $response = $this->actingAs($seller)
            ->get(route('audit-log.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Seller/Profile/AuditLog')
                ->where('auditLog.summary.operations_events', 1)
                ->where('auditLog.summary.staff_events', 1)
                ->where('auditLog.summary.finance_events', 3)
                ->where('auditLog.summary.billing_events', 1)
                ->has('auditLog.summary.coverage', 6)
                ->has('auditLog.entries', 6)
            );

        $entries = collect($response->viewData('page')['props']['auditLog']['entries'] ?? []);

        $this->assertSame([
            'billing' => 1,
            'finance' => 3,
            'operations' => 1,
            'staff' => 1,
        ], $entries->groupBy('category')->map->count()->sortKeys()->all());
    }

    public function test_staff_can_view_personal_activity_history_with_rbac_filtering(): void
    {
        $seller = User::factory()->artisanApproved()->create();
        $staff = User::factory()->staff($seller)->create([
            'email_verified_at' => now(),
            'name' => 'Rider Ken',
        ]);
        $otherStaff = User::factory()->staff($seller)->create([
            'email_verified_at' => now(),
            'name' => 'Clerk Joy',
        ]);

        // Create log entry for the owner
        SellerActivityLog::create([
            'seller_owner_id' => $seller->id,
            'actor_user_id' => $seller->id,
            'actor_type' => 'owner',
            'category' => 'operations',
            'module' => 'products',
            'event_type' => 'product_created',
            'severity' => 'success',
            'status' => 'active',
            'title' => 'Product Created By Owner',
            'summary' => 'Sand Vase was added to the catalog.',
            'subject_type' => \App\Models\Product::class,
            'subject_id' => 99,
            'subject_label' => 'Sand Vase',
            'details' => [],
            'occurred_at' => now()->subMinutes(10),
        ]);

        // Create log entry for rider Ken
        SellerActivityLog::create([
            'seller_owner_id' => $seller->id,
            'actor_user_id' => $staff->id,
            'actor_type' => 'staff',
            'category' => 'operations',
            'module' => 'orders',
            'event_type' => 'order_dispatched',
            'severity' => 'info',
            'status' => 'completed',
            'title' => 'Order Delivered by Rider',
            'summary' => 'Order was delivered to customer.',
            'subject_type' => \App\Models\Product::class,
            'subject_id' => 100,
            'subject_label' => 'Order #100',
            'details' => [],
            'occurred_at' => now()->subMinutes(5),
        ]);

        // Create log entry for clerk Joy
        SellerActivityLog::create([
            'seller_owner_id' => $seller->id,
            'actor_user_id' => $otherStaff->id,
            'actor_type' => 'staff',
            'category' => 'operations',
            'module' => 'inventory',
            'event_type' => 'stock_updated',
            'severity' => 'info',
            'status' => 'completed',
            'title' => 'Stock Counted by Clerk',
            'summary' => 'Inventory counted.',
            'subject_type' => \App\Models\Product::class,
            'subject_id' => 101,
            'subject_label' => 'Clay',
            'details' => [],
            'occurred_at' => now()->subMinute(),
        ]);

        $response = $this->actingAs($staff)
            ->get(route('audit-log.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Seller/Profile/AuditLog')
                ->where('auditLog.summary.is_staff_view', true)
                ->where('auditLog.summary.total_events', 1)
                ->has('auditLog.entries', 1)
                ->where('auditLog.entries.0.title', 'Order Delivered by Rider')
            );

        $this->assertCount(1, $response->viewData('page')['props']['auditLog']['entries']);
    }

    public function test_seller_owner_can_export_audit_log_csv(): void
    {
        $seller = User::factory()->artisanApproved()->create([
            'shop_name' => 'Clay Ledger',
        ]);

        SellerActivityLog::create([
            'seller_owner_id' => $seller->id,
            'actor_user_id' => $seller->id,
            'actor_type' => 'owner',
            'category' => 'operations',
            'module' => 'products',
            'event_type' => 'product_created',
            'severity' => 'success',
            'status' => 'active',
            'title' => 'Product Created',
            'summary' => 'Sand Vase was added to the catalog.',
            'subject_type' => \App\Models\Product::class,
            'subject_id' => 99,
            'subject_label' => 'Sand Vase',
            'reference' => 'SKU-TEST-001',
            'amount_label' => 'PHP 499.00',
            'details' => [],
            'occurred_at' => now(),
        ]);

        $response = $this->actingAs($seller)
            ->get(route('audit-log.export', [
                'category' => 'operations',
            ]))
            ->assertOk();

        $this->assertStringContainsString('attachment; filename="audit_log_', $response->headers->get('Content-Disposition'));
        
        $content = $response->streamedContent();
        $this->assertStringContainsString('"Occurred At",Category,Module,"Event Type",Severity,Status,Title,Summary,Actor,"Actor Type",Subject,Reference,Amount,Details', $content);
        $this->assertStringContainsString('Product Created', $content);
        $this->assertStringContainsString('Sand Vase', $content);
    }

    public function test_staff_cannot_export_audit_log_csv(): void
    {
        $seller = User::factory()->artisanApproved()->create();
        $staff = User::factory()->staff($seller)->create([
            'email_verified_at' => now(),
        ]);
        StaffAttendanceSession::create([
            'staff_user_id' => $staff->id,
            'seller_owner_id' => $seller->id,
            'attendance_date' => now(config('app.workshop_timezone'))->toDateString(),
            'clock_in_at' => now(config('app.timezone'))->subHour(),
            'last_heartbeat_at' => now(config('app.timezone')),
            'worked_minutes' => 60,
        ]);

        $this->actingAs($staff)
            ->get(route('audit-log.export'))
            ->assertForbidden();
    }
}
