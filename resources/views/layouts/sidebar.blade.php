@php
    use App\Enums\RolesEnum;
@endphp

<!-- ======= Sidebar ======= -->
<aside id="sidebar" class="sidebar">

    <ul class="sidebar-nav" id="sidebar-nav">

        <x-menu-main
            title="Dashboard"
            route="dashboard"
            type="single"
            icon="bi bi-grid"
        />

        <li class="nav-heading">Menu</li>

        @if(use_roles_sidebar(RolesEnum::ROOMALLOCATOR) || use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::SUPERADMIN) || use_roles_sidebar(RolesEnum::REGISTRAR))
            <x-menu-main
                title="All Registrants"
                route="all_registrant"
                type="single"
                icon="bi bi-people"
            />
        @endif

        @if(use_roles_sidebar(RolesEnum::ROOMALLOCATOR) || use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::SUPERADMIN))

            <x-menu-main
                title="Room Allocation"
                route="allocate_room"
                type="single"
                icon="ri-hotel-bed-fill fs-5"
            />

            <x-menu-main
                title="Batch Room Allocation"
                route="batch_room_allocation"
                type="single"
                icon="bi bi-door-open-fill"
            />

            <x-menu-main
                title="Occupancy Report"
                route="occupancy_report"
                type="single"
                icon="bi bi-house-fill"
            />
        @endif

        @if(use_roles_sidebar(RolesEnum::FINANCE) || use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::SUPERADMIN))
            <x-menu-main
                title="Finance"
                type="multi"
                icon="bi bi-cash-coin"
                id="finance-nav"
                :routes_array="['payments', 'financial_entries', 'financial_report', 'outstanding_balances', 'cash_payments', 'payment_attempts', 'paystack_reconciliation']"
            >
                <x-menu-item route="payments" title="Online Payment" />

                <x-menu-item route="financial_entries" title="Financial Entries" />

                <x-menu-item route="financial_report" title="Financial Report" />

                <x-menu-item route="outstanding_balances" title="Outstanding Balances" />

                <x-menu-item route="cash_payments" title="Cash Payments" />

                <x-menu-item route="payment_attempts" title="Payment Attempts" />

                <x-menu-item route="paystack_reconciliation" title="Paystack Reconciliation" />

            </x-menu-main>
        @endif

        @if(use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::SUPERADMIN))
            <x-menu-main title="Messages" route="messages" type="single" icon="bi bi-chat-dots" />
        @endif

        @if(use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::ROOMALLOCATOR) || use_roles_sidebar(RolesEnum::FINANCE) || use_roles_sidebar(RolesEnum::SUPERADMIN))
            <x-menu-main
                title="Reports"
                type="multi"
                icon="bi bi-bar-chart-line"
                id="reports-nav"
                :routes_array="['demographics_report', 'notification_log', 'tokens_report']"
            >
                <x-menu-item route="demographics_report" title="Demographics" />

                <x-menu-item route="notification_log" title="Notification Delivery" />

                @if(use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::SUPERADMIN))
                    <x-menu-item route="tokens_report" title="Login Tokens" />
                @endif

            </x-menu-main>
        @endif

        {{-- Each link shows only to the roles its page allows (routes/admin.php, routes/auth.php). --}}
        @php
            // The System Admin menu is not for Super Admin.
            $isSetupAdmin = use_roles_sidebar(RolesEnum::SYSTEMADMIN);
            $isDeveloper = use_roles_sidebar(RolesEnum::SYSTEMDEVELOPER);
        @endphp

        @if($isSetupAdmin || use_roles_sidebar(RolesEnum::SUPERADMIN))
            <x-menu-main
                title="Forms"
                route="forms"
                type="single"
                icon="bi bi-journal-text"
            />
        @endif

        @if($isSetupAdmin || $isDeveloper)
            <x-menu-main
                title="System Admin"
                type="multi"
                icon="bi bi-gear-fill"
                id="sys-admin-nav"
                :routes_array="['users', 'venues', 'events', 'roles', 'permissions', 'categories', 'accommodations', 'room', 'downloads', 'audit_log']"
            >
                @if($isSetupAdmin)
                    <x-menu-item route="users" title="User Management" />

                    <x-menu-item route="venues" title="Venue Setup" />

                    <x-menu-item route="events" title="Events" />

                    <x-menu-item route="categories" title="Lookups" />

                    <x-menu-item route="downloads" title="Downloads" />
                @endif

                @if($isDeveloper)
                    <x-menu-item route="roles" title="Roles" />

                    <x-menu-item route="permissions" title="Permissions" />

                    <x-menu-item route="audit_log" title="Audit Log" />
                @endif

            </x-menu-main>
        @endif

    </ul>

</aside><!-- End Sidebar-->
