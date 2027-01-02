import {
    BrowserRouter as Router,
    Routes,
    Route,
    Navigate
} from 'react-router-dom';

import Login from './pages/Login/Login';
import OtpVerify from './pages/Login/OtpVerify';
import AdminLayout from './layouts/AdminLayout/AdminLayout';

import Dashboard from './pages/Dashboard/Dashboard';

import DeviceMaintenance
    from './pages/Inward/DeviceMaintenance/DeviceMaintenance';

import SimMaintenance
    from './pages/Inward/SimMaintenance/SimMaintenance';

import InwardReports
    from './pages/Inward/InwardReports/InwardReports';

import Dealers
    from './pages/Outward/Dealers/Dealers';

import DealerSimActivation
    from './pages/Outward/DealerSimActivation/DealerSimActivation';

import Technicians
    from './pages/Outward/Technicians/Technicians';

import InstallationPersonsPage
    from './pages/InstallationPersons/InstallationPersonsPage';

import DealerReports
    from './pages/Outward/DealerReports/DealerReports';

import StockManagement
    from './pages/StockManagement/StockManagement';
import PersonnelAvailableAssetsPage
    from './pages/StockManagement/PersonnelAvailableAssetsPage';

import StockTransferPage
    from './pages/StockTransfer/StockTransferPage';

import CourierPage
    from './pages/Courier/CourierPage';
import CourierRecipientVerificationPage
    from './pages/Courier/CourierRecipientVerificationPage';

import ProtectedRoute
    from './components/ProtectedRoute/ProtectedRoute';
import { useAuth } from './context/AuthContext';

import RolesPermissionsPage
    from './pages/Settings/RolesPermissionsPage';

import UsersPage
    from './pages/Settings/UsersPage';
import SwitchAccountPage
    from './pages/Settings/SwitchAccountPage';

import DeviceAlertPage
    from './pages/DeviceAlert/DeviceAlertPage';

import ChangePasswordPage
    from './pages/Settings/ChangePasswordPage';

import DeviceTypesPage
    from './pages/DeviceTypes/DeviceTypesPage';

import SimValidityPage
    from './pages/Settings/SimValidityPage';

import PlatformPage
    from './pages/platforms/platformpage';

import VehicleTypesPage
    from './pages/vehicletypes/vehicletypespage';

import LeadClosuresPage
    from './pages/leadclosures/leadclosurespage';

import SaleAmountsPage
    from './pages/saleamounts/saleamountspage';

import PendingPayments from './pages/Payments/PendingPayments';
import HistoryPage from './pages/History/HistoryPage';
import SupportPage from './pages/Support/SupportPage';
import AttendancePage from './pages/Attendance/AttendancePage';
import AttendanceSettingsPage from './pages/Attendance/AttendanceSettingsPage';
import TransactionIdLookupPage from './pages/Settings/TransactionIdLookupPage';
import PaymentModesPage from './pages/Settings/PaymentModesPage';
import EmployeeWorkingReportsPage from './pages/Reports/EmployeeWorkingReportsPage';
import PipelineManagementPage from './pages/CRM/PipelineManagementPage';
import CampaignManagementPage from './pages/CRM/CampaignManagementPage';
import CampaignReportPage from './pages/CRM/CampaignReportPage';
import LeadStatusMasterPage from './pages/CRM/LeadStatusMasterPage';
import LeadStageMasterPage from './pages/CRM/LeadStageMasterPage';
import LeadManagementPage from './pages/CRM/LeadManagementPage';
import LeadDistributionPage from './pages/CRM/LeadDistributionPage';
import FollowupsPage from './pages/CRM/FollowupsPage';
import LeadConverterPage from './pages/CRM/LeadConverterPage';
import FormApprovalPage from './pages/CRM/FormApprovalPage';
import RejectedVehiclesPage from './pages/CRM/RejectedVehiclesPage';
import AssignedInstallationsPage from './pages/CRM/AssignedInstallationsPage';
import InstallerJobsPage from './pages/CRM/InstallerJobsPage';


// ============================================================
// CUSTOMER MANAGEMENT
// ============================================================

// Customer LIST page
import CustomerDetailsPage
    from './pages/customers/customerdetailspage';

// Customer VIEW page
import CustomerViewPage
    from './pages/customers/customerviewpage';

import CustomerReportsPage
    from './pages/customers/CustomerReportsPage';

import CustomerPaymentVerificationPage
    from './pages/customers/CustomerPaymentVerificationPage';

import MyCustomerVerificationsPage
    from './pages/customers/MyCustomerVerificationsPage';

import RenewalsPage
    from './pages/renewals/renewalspage';

import RenewalFollowupsPage
    from './pages/renewals/RenewalFollowupsPage';

import RenewalStatusPage
    from './pages/renewals/RenewalStatusPage';

import RenewalActionVerificationPage
    from './pages/renewals/RenewalActionVerificationPage';

import SimLifecyclePage
    from './pages/simlifecycle/simlifecyclepage';

// Customer CREATE / STEP 1 page
import CustomerCreatePage
    from './pages/customers/customercreatepage';

// Customer VEHICLE / STEP 2 page
import CustomerVehicleDetailsPage
    from './pages/customers/customervehicledetailspage';

// Customer INSTALLATION / STEP 3 page
import InstallationDetailsPage
    from './pages/customers/installationdetailspage';

// Customer PAYMENT PART 1 / STEP 4 page
import PaymentDetailsPart1Page
    from './pages/customers/paymentdetailspart1page';

// Customer PAYMENT PART 2 / STEP 5 page
import PaymentDetailsPart2Page
    from './pages/customers/paymentdetailspart2page';


const DefaultLandingRoute = () => {
    const { hasPermission } = useAuth();
    const destination = hasPermission('crm_installations.view') &&
        !hasPermission('dashboard.view')
        ? '/crm/my-installations'
        : '/dashboard';

    return <Navigate to={destination} replace />;
};

function App() {

    return (

        <Router>

            <Routes>

                {/* =====================================================
                    LOGIN
                ===================================================== */}

                <Route
                    path="/login"
                    element={<Login />}
                />
                <Route
                    path="/verify-otp"
                    element={<OtpVerify />}
                />


                {/* =====================================================
                    ADMIN LAYOUT
                ===================================================== */}

                <Route
                    path="/"
                    element={
                        <ProtectedRoute>
                            <AdminLayout />
                        </ProtectedRoute>
                    }
                >

                    {/* =================================================
                        DEFAULT
                    ================================================= */}

                    <Route
                        index
                        element={<DefaultLandingRoute />}
                    />


                    {/* =================================================
                        DASHBOARD
                    ================================================= */}

                    <Route
                        path="dashboard"
                        element={
                            <ProtectedRoute permission="dashboard.view">
                                <Dashboard />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="switch-account"
                        element={
                            <ProtectedRoute role={['Super Admin', 'super_admin', 'superadmin', 'super-admin']}>
                                <SwitchAccountPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="history"
                        element={
                            <ProtectedRoute permission="history.view">
                                <HistoryPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="support"
                        element={
                            <ProtectedRoute permission="support.view">
                                <SupportPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="attendance"
                        element={
                            <ProtectedRoute permission={['attendance.view', 'attendance.self.view']}>
                                <AttendancePage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="employee-working-reports"
                        element={
                            <ProtectedRoute permission={[
                                'employee_working_reports.view',
                                'employee_working_reports.own.view'
                            ]}>
                                <EmployeeWorkingReportsPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        INWARD
                    ================================================= */}

                    <Route
                        path="inward/devices"
                        element={
                            <ProtectedRoute
                                permission="devices.view"
                            >
                                <DeviceMaintenance />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="inward/sims"
                        element={
                            <ProtectedRoute
                                permission="sims.view"
                            >
                                <SimMaintenance />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="inward/reports"
                        element={
                            <ProtectedRoute
                                permission="inward_reports.view"
                            >
                                <InwardReports />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        OUTWARD
                    ================================================= */}

                    <Route
                        path="outward/dealers"
                        element={
                            <ProtectedRoute
                                permission="dealers.view"
                            >
                                <Dealers />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="outward/dealer-sim-activation"
                        element={
                            <ProtectedRoute
                                permission="dealer_sim_activation.view"
                            >
                                <DealerSimActivation />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="outward/technicians"
                        element={
                            <ProtectedRoute
                                permission="technicians.view"
                            >
                                <Technicians />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="outward/reports"
                        element={
                            <ProtectedRoute
                                permission="outward_reports.view"
                            >
                                <DealerReports />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="installation-persons"
                        element={
                            <ProtectedRoute
                                permission={['dealers.view', 'technicians.view']}
                            >
                                <InstallationPersonsPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        STOCK MANAGEMENT
                    ================================================= */}

                    <Route
                        path="stock"
                        element={
                            <ProtectedRoute
                                permission="stock.view"
                            >
                                <StockManagement />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="available-devices"
                        element={
                            <ProtectedRoute permission="personnel_assets.view">
                                <PersonnelAvailableAssetsPage assetType="device" />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="available-sims"
                        element={
                            <ProtectedRoute permission="personnel_assets.view">
                                <PersonnelAvailableAssetsPage assetType="sim" />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="stock-transfer"
                        element={
                            <ProtectedRoute
                                permission="stock_transfer.view"
                            >
                                <StockTransferPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        DEVICE ALERT
                    ================================================= */}

                    <Route
                        path="device-alert"
                        element={
                            <ProtectedRoute
                                permission="device_alert.view"
                            >
                                <DeviceAlertPage />
                            </ProtectedRoute>
                        }
                    />

                    {/* =================================================
                        COURIER
                    ================================================= */}

                    <Route
                        path="courier"
                        element={
                            <ProtectedRoute
                                permission="courier.view"
                            >
                                <CourierPage />
                            </ProtectedRoute>
                        }
                    />
                    <Route
                        path="courier/recipient-verification"
                        element={
                            <ProtectedRoute permission="courier.approve">
                                <CourierRecipientVerificationPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        DEVICE TYPES
                    ================================================= */}

                    <Route
                        path="device-types"
                        element={
                            <ProtectedRoute
                                permission="device_types.view"
                            >
                                <DeviceTypesPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        SETTINGS
                    ================================================= */}

                    <Route
                        path="settings/roles-permissions"
                        element={
                            <ProtectedRoute
                                permission="roles.view"
                            >
                                <RolesPermissionsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="settings/users"
                        element={
                            <ProtectedRoute
                                permission="users.view"
                            >
                                <UsersPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="settings/transaction-id-lookup"
                        element={
                            <ProtectedRoute permission="transaction_ids.lookup">
                                <TransactionIdLookupPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="settings/attendance"
                        element={
                            <ProtectedRoute permission="attendance.settings">
                                <AttendanceSettingsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="settings/change-password"
                        element={
                            <ProtectedRoute
                                permission="password.change"
                            >
                                <ChangePasswordPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="settings/sim-validity"
                        element={
                            <ProtectedRoute
                                permission="sim_validity.view"
                            >
                                <SimValidityPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        MASTER SETTINGS
                    ================================================= */}

                    <Route
                        path="/platforms"
                        element={
                            <ProtectedRoute
                                permission="platforms.view"
                            >
                                <PlatformPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/payment-modes"
                        element={
                            <ProtectedRoute permission={['payment_modes.view', 'payment_modes.add', 'payment_modes.edit', 'payment_modes.delete']}>
                                <PaymentModesPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/pipelines"
                        element={
                            <ProtectedRoute
                                permission="crm_pipelines.view"
                            >
                                <PipelineManagementPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/campaigns"
                        element={
                            <ProtectedRoute permission="crm_campaigns.view">
                                <CampaignManagementPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/campaigns/:campaignId"
                        element={
                            <ProtectedRoute permission="crm_campaigns.view">
                                <CampaignReportPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/lead-statuses"
                        element={
                            <ProtectedRoute permission="crm_lead_status.view">
                                <LeadStatusMasterPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/lead-stages"
                        element={
                            <ProtectedRoute permission={[
                                'crm_lead_stage.view',
                                'crm_lead_stage.add',
                                'crm_lead_stage.edit',
                                'crm_lead_stage.activate'
                            ]}>
                                <LeadStageMasterPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/leads"
                        element={
                            <ProtectedRoute permission="crm_leads.view">
                                <LeadManagementPage scope="all" />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/my-leads"
                        element={
                            <ProtectedRoute permission={['crm_leads.my_view', 'crm_leads.view']}>
                                <LeadManagementPage scope="my" />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/lead-distribution"
                        element={
                            <ProtectedRoute permission="crm_leads.assign">
                                <LeadDistributionPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/follow-ups"
                        element={
                            <ProtectedRoute permission="crm_followups.view">
                                <FollowupsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/lead-converter"
                        element={
                            <ProtectedRoute permission="crm_closures.add">
                                <LeadConverterPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/form-approval"
                        element={
                            <ProtectedRoute permission="crm_closures.approve">
                                <FormApprovalPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/reject-list"
                        element={
                            <ProtectedRoute permission="crm_rejected_vehicles.view">
                                <RejectedVehiclesPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/assigned-installations"
                        element={
                            <ProtectedRoute permission={['crm_installations.assign', 'crm_installations.manage']}>
                                <AssignedInstallationsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/crm/my-installations"
                        element={
                            <ProtectedRoute permission="crm_installations.view">
                                <InstallerJobsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/vehicle-types"
                        element={
                            <ProtectedRoute
                                permission="vehicle_types.view"
                            >
                                <VehicleTypesPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/lead-closures"
                        element={
                            <ProtectedRoute
                                permission="lead_closures.view"
                            >
                                <LeadClosuresPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/sale-amounts"
                        element={
                            <ProtectedRoute
                                permission="sale_amounts.view"
                            >
                                <SaleAmountsPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* =================================================
                        CUSTOMER MANAGEMENT
                    ================================================= */}


                    {/* -------------------------------------------------
                        CUSTOMER LIST

                        Sidebar -> Customer Details

                        URL:
                        /customer-management/details
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <CustomerDetailsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/reports"
                        element={
                            <ProtectedRoute
                                permission="customer_reports.view"
                            >
                                <CustomerReportsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/verification"
                        element={
                            <ProtectedRoute
                                permission="customer_payment_verification.review"
                            >
                                <CustomerPaymentVerificationPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/renewal-verification"
                        element={
                            <ProtectedRoute
                                permission="renewal_verification.review"
                            >
                                <RenewalActionVerificationPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/my-verifications"
                        element={
                            <ProtectedRoute permission={['customers.add', 'customers.edit', 'courier.add', 'customer_verification.delete_draft']}>
                                <MyCustomerVerificationsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/renewals"
                        element={
                            <ProtectedRoute permission={[
                                'customer_renewals.view',
                                'customer_renewals.edit',
                                'customer_renewals.renew',
                                'renewals.view',
                                'renewals.edit'
                            ]}>
                                <RenewalsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/renewal-followups"
                        element={
                            <ProtectedRoute permission="renewal_followups.view">
                                <RenewalFollowupsPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/renewal-statuses"
                        element={
                            <ProtectedRoute permission="renewal_followup_statuses.view">
                                <RenewalStatusPage />
                            </ProtectedRoute>
                        }
                    />

                    <Route
                        path="/customer-management/sim-lifecycle"
                        element={
                            <ProtectedRoute permission="sim_lifecycle.view">
                                <SimLifecyclePage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        ADD CUSTOMER - STEP 1

                        Add Customer button

                        URL:
                        /customer-management/details/add
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/add"
                        element={
                            <ProtectedRoute
                                permission="customers.add"
                            >
                                <CustomerCreatePage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        EXISTING CUSTOMER - STEP 1

                        Used when coming BACK from Vehicle Details.

                        URL:
                        /customer-management/details/3

                        Customer ID = 3
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/:customerId"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <CustomerCreatePage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        EXISTING CUSTOMER - VIEW MODE

                        Used when clicking View from customer list.

                        URL:
                        /customer-management/details/11/view
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/:customerId/view"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <CustomerViewPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        EXISTING CUSTOMER - EDIT MODE

                        Used when clicking Edit from the structured view page.

                        URL:
                        /customer-management/details/11/edit
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/:customerId/edit"
                        element={
                            <ProtectedRoute
                                permission="customers.edit"
                            >
                                <CustomerViewPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        VEHICLE DETAILS - STEP 2

                        URL:
                        /customer-management/details/vehicle/3
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/vehicle/:customerId"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <CustomerVehicleDetailsPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        INSTALLATION DETAILS - STEP 3

                        URL:
                        /customer-management/details/installation/:customerId
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/installation/:customerId"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <InstallationDetailsPage />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        PAYMENT DETAILS - STEP 4

                        URL:
                        /customer-management/details/payment/:customerId
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/payment/:customerId"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <PaymentDetailsPart1Page />
                            </ProtectedRoute>
                        }
                    />


                    {/* -------------------------------------------------
                        PAYMENT DETAILS - STEP 5

                        URL:
                        /customer-management/details/payment-details/:customerId
                    ------------------------------------------------- */}

                    <Route
                        path="/customer-management/details/payment-details/:customerId"
                        element={
                            <ProtectedRoute
                                permission="customers.view"
                            >
                                <PaymentDetailsPart2Page />
                            </ProtectedRoute>
                        }
                    />
                    <Route
    path="/payments/pending"
    element={
        <ProtectedRoute permission="pending_payments.view">
            <PendingPayments />
        </ProtectedRoute>
    }
/>


                </Route>

            </Routes>

        </Router>
    );
}

export default App;