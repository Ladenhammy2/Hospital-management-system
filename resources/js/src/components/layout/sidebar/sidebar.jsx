import { useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    Archive,
    Award,
    BadgePercent,
    Banknote,
    BarChart3,
    BedDouble,
    BellRing,
    Boxes,
    ArrowLeftRight,
    BedSingle,
    Bell,
    Bone,
    BookMarked,
    BookOpen,
    BookUser,
    Briefcase,
    Calculator,
    CalendarClock,
    CalendarDays,
    CalendarOff,
    CalendarRange,
    Cable,
    ChevronDown,
    Church,
    Building2,
    ClipboardCheck,
    ClipboardList,
    Clock,
    Copy,
    CreditCard,
    Database,
    Dna,
    Cpu,
    DoorOpen,
    Droplets,
    Factory,
    FileText,
    Flag,
    FolderTree,
    FlaskConical,
    Container,
    Syringe,
    Ban,
    Ruler,
    ListChecks,
    SlidersHorizontal,
    GraduationCap,
    Group,
    HandCoins,
    HeartHandshake,
    HeartPulse,
    HelpCircle,
    History,
    Hospital,
    IdCard,
    KeyRound,
    Languages,
    Landmark,
    LayoutDashboard,
    LayoutGrid,
    Layers,
    Link2,
    ListOrdered,
    ListTree,
    MapPin,
    Megaphone,
    MessageSquareText,
    Microscope,
    Monitor,
    Network,
    Package,
    PackagePlus,
    PanelLeftClose,
    PanelLeftOpen,
    PersonStanding,
    Pill,
    PillBottle,
    Printer,
    Radiation,
    PenLine,
    ReceiptText,
    Repeat,
    Route,
    Scale,
    ScanLine,
    Scissors,
    Send,
    Settings,
    Share2,
    ShieldCheck,
    ShieldAlert,
    ShieldPlus,
    ShoppingCart,
    Stamp,
    Stethoscope,
    Store,
    Tablets,
    TestTube,
    Thermometer,
    TriangleAlert,
    Tag,
    Ticket,
    Umbrella,
    Undo2,
    UserCog,
    UserPlus,
    Users,
    UsersRound,
    Wallet,
    Warehouse,
} from 'lucide-react';
import { cn } from '@/src/lib/utils';
import { appBase } from '@/src/lib/url';
import { usePermissions } from '@/src/hooks/use-permissions';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/src/components/ui/tooltips';

const MAIN_MENU = [
    { label: 'Dashboard', href: 'dashboard', icon: LayoutDashboard },
    { label: 'Patients', href: 'patients', icon: Users, children: [
        { label: 'Patient List', href: 'patients', icon: Users, permission: 'B1.2.view' },
        { label: 'New Patient', href: 'patients/new', icon: UserPlus, permission: 'B1.1.view' },
        { label: 'Duplicates & Merge', href: 'patients/duplicates', icon: Copy, permission: 'B1.4.view' },
        { label: 'Sponsors & Insurers', href: 'masters/sponsors', icon: Building2, permission: 'B1.8.view' },
    ] },
    { label: 'Appointments', href: 'appointments', icon: CalendarDays, permission: 'B2.3.view' },
    { label: 'Visits & Queue', href: 'visits/check-in', icon: Ticket, children: [
        { label: 'Check-in Desk', href: 'visits/check-in', icon: ClipboardCheck, permission: 'B3.1.view' },
        { label: 'Queue Desk', href: 'visits/queue', icon: ListOrdered, permission: 'B3.2.view' },
        { label: 'Triage Lane', href: 'visits/triage', icon: HeartPulse, permission: 'B3.4.view' },
        { label: 'Nursing Tasks', href: 'visits/nursing-tasks', icon: ClipboardCheck, permission: 'B4.5.view' },
        { label: 'Queue Board', href: 'visits/board', icon: Monitor, permission: 'B3.3.view' },
        { label: 'Visit History', href: 'visits/history', icon: History, permission: 'B3.5.view' },
        { label: 'Patient Timeline', href: 'patients/timeline', icon: History, permission: 'B5.13.view' },
        { label: 'Referrals', href: 'visits/referrals', icon: ArrowLeftRight, permission: 'B3.6.view' },
        { label: 'Doctor Worklist', href: 'consultations', icon: Stethoscope, permission: 'B5.1.view' },
    ] },
    { label: 'Laboratory', href: 'laboratory', icon: FlaskConical, children: [
        { label: 'Lab Worklist', href: 'laboratory', icon: TestTube, permission: 'B6.1.view' },
        { label: 'Result Entry', href: 'laboratory/results', icon: PenLine, permission: 'B6.5.view' },
        { label: 'Validation', href: 'laboratory/validation', icon: Stamp, permission: 'B6.6.view' },
        { label: 'Result Reports', href: 'laboratory/reports', icon: FileText, permission: 'B6.7.view' },
        { label: 'Critical Alerts', href: 'laboratory/alerts', icon: BellRing, permission: 'B6.8.view' },
        { label: 'QC Records', href: 'laboratory/qc', icon: ShieldCheck, permission: 'B6.9.view' },
        { label: 'Analyzer Logs', href: 'laboratory/analyzer-logs', icon: Cable, permission: 'B6.10.view' },
        { label: 'Referrals', href: 'laboratory/referrals', icon: Send, permission: 'B6.11.view' },
        { label: 'Lab Stock', href: 'laboratory/stock', icon: Boxes, permission: 'B6.12.view' },
    ] },
    { label: 'Radiology', href: 'radiology', icon: Radiation, children: [
        { label: 'Worklist', href: 'radiology', icon: ScanLine, permission: 'B7.1.view' },
        { label: 'Walk-in Request', href: 'radiology/walk-in', icon: UserPlus, permission: 'B7.6.view' },
    ] },
    { label: 'Procedures', href: 'procedure-room', icon: Scissors, children: [
        { label: 'Room Worklist', href: 'procedure-room', icon: Scissors, permission: 'B4.6.view' },
        { label: 'Walk-in Request', href: 'procedure-room/walk-in', icon: UserPlus, permission: 'B4.7.view' },
        { label: 'Consumable Kits', href: 'procedure-room/kits', icon: PackagePlus, permission: 'B4.10.view' },
    ] },
    { label: 'Pharmacy', href: 'pharmacy', icon: Pill, children: [
        { label: 'Queue & Returns', href: 'pharmacy', icon: ListOrdered, permission: 'B8.1.view' },
        { label: 'Counter Sale', href: 'pharmacy/sale', icon: PillBottle, permission: 'B8.3.view' },
        { label: 'Stock', href: 'pharmacy/stock', icon: Boxes, permission: 'B8.6.view' },
        { label: 'Expiry Alerts', href: 'pharmacy/expiry', icon: TriangleAlert, permission: 'B8.7.view' },
        { label: 'Controlled Register', href: 'pharmacy/controlled-register', icon: ShieldCheck, permission: 'B8.6.view' },
        { label: 'Drug Prices', href: 'pharmacy/prices', icon: Tag, permission: 'A8.24.view' },
    ] },
    { label: 'Procurement', href: 'procurement/requisitions', icon: ShoppingCart, children: [
        { label: 'Requisitions', href: 'procurement/requisitions', icon: ClipboardList, permission: 'B10.1.view' },
        { label: 'Purchase Orders', href: 'procurement/orders', icon: ShoppingCart, permission: 'B10.2.view' },
        { label: 'Supplier Invoices', href: 'procurement/invoices', icon: ReceiptText, permission: 'B10.4.view' },
        { label: 'Stock Transfers', href: 'transfers', icon: ArrowLeftRight, permission: 'B10.7.view' },
        { label: 'Department Indents', href: 'indents', icon: ClipboardList, permission: 'B10.8.view' },
        { label: 'Reorder Alerts', href: 'alerts/reorder', icon: BellRing, permission: 'B10.12.view' },
        { label: 'Stock Takes', href: 'stock-takes', icon: ClipboardCheck, permission: 'B10.10.view' },
        { label: 'Supplier Returns', href: 'supplier-returns', icon: Undo2, permission: 'B10.11.view' },
        { label: 'Consumption Reports', href: 'reports/consumption', icon: BarChart3, permission: 'B10.13.view' },
        { label: 'Suppliers', href: 'masters/suppliers', icon: Package, permission: 'A8.14.view' },
    ] },
    { label: 'Billing', href: 'billing/invoices', icon: CreditCard, children: [
        { label: 'Receipts', href: 'billing/invoices', icon: ReceiptText, permission: 'B9.1.view' },
        { label: 'OP Invoices', href: 'billing/op-invoice', icon: FileText, permission: 'B9.1.view' },
        { label: 'Payments', href: 'payments', icon: CreditCard, permission: 'B9.3.view' },
        { label: 'Claims', href: 'billing/claims', icon: ShieldCheck, permission: 'B9.4.view' },
        { label: 'Pre-authorizations', href: 'billing/preauths', icon: ShieldPlus, permission: 'B11.1.view' },
        { label: 'Later Billing', href: 'billing/later-billing', icon: Building2, permission: 'B9.12.view' },
        { label: 'Deposits', href: 'billing/deposits', icon: Wallet, permission: 'B9.11.view' },
        { label: 'Cashier Shifts', href: 'shifts', icon: DoorOpen, permission: 'B9.8.view' },
        { label: 'Service Tariffs', href: 'billing/service-prices', icon: Tag, permission: 'A9.4.view' },
        { label: 'Daily Collection', href: 'billing/reports/daily-collection', icon: Banknote, permission: 'B9.9.view' },
        { label: 'Debtors', href: 'billing/reports/debtors', icon: ReceiptText, permission: 'B9.10.view' },
    ] },
    { label: 'Finance', href: 'finance/journals', icon: Landmark, children: [
        { label: 'Journal Entries', href: 'finance/journals', icon: BookOpen, permission: 'B12.1.view' },
        { label: 'Receivables & Payables', href: 'finance/ar-ap', icon: Scale, permission: 'B12.2.view' },
        { label: 'Supplier Payments', href: 'finance/supplier-payments', icon: CreditCard, permission: 'B12.3.view' },
        { label: 'Expense Entry', href: 'finance/expenses', icon: ReceiptText, permission: 'B12.4.view' },
        { label: 'Trial Balance & Statements', href: 'finance/statements', icon: BarChart3, permission: 'B12.5.view' },
    ] },
    { label: 'HRM', href: 'hr', icon: Briefcase, children: [
        { label: 'Staff / Employees', href: 'hr/staff', icon: Users, permission: 'A3.1.view' },
        { label: 'Duty Roster', href: 'hr/roster', icon: CalendarRange, permission: 'B13.3.view' },
        { label: 'Attendance', href: 'hr/attendance', icon: Clock, permission: 'B13.1.view' },
        { label: 'Leave Management', href: 'hr/leaves', icon: Umbrella, permission: 'B13.2.view' },
        { label: 'Payroll', href: 'hr/payroll', icon: Banknote, permission: 'B13.4.view' },
        { label: 'My Payslips', href: 'hr/my-payslips', icon: Wallet },
        { label: 'Designations', href: 'hr/designations', icon: Award, permission: 'A3.2.view' },
        { label: 'Shift Definitions', href: 'hr/shift-definitions', icon: Clock, permission: 'A3.6.view' },
        { label: 'Leave Types', href: 'hr/leave-types', icon: CalendarOff, permission: 'A3.7.view' },
        { label: 'Holidays Calendar', href: 'hr/holidays', icon: CalendarDays, permission: 'A3.8.view' },
        { label: 'Qualification Types', href: 'hr/qualification-types', icon: GraduationCap, permission: 'A3.9.view' },
    ] },
    { label: 'Doctors', href: 'doctors', icon: Stethoscope, children: [
        { label: 'Specialties & Sub-specialties', href: 'doctors/specialties', icon: HeartPulse, permission: 'A3.3.view' },
        { label: 'Doctor Profiles', href: 'doctors/profiles', icon: IdCard, permission: 'A3.4.view' },
        { label: 'Schedules / Shifts', href: 'doctors/schedules', icon: CalendarDays, permission: 'A3.5.view' },
        { label: 'Professional Councils', href: 'doctors/councils', icon: ShieldCheck, permission: 'A3.10.view' },
    ] },
    { label: 'Activity', href: 'activity', icon: Activity },
];

const MASTER_MENU = [
    { label: 'Departments', href: 'masters/departments', icon: Network, permission: 'A2.1.view' },
    { label: 'Clinics / Sub-depts', href: 'masters/clinics', icon: Stethoscope, permission: 'A2.2.view' },
    { label: 'Wards / Units', href: 'masters/wards', icon: BedDouble, permission: 'A2.3.view' },
    { label: 'Rooms', href: 'masters/rooms', icon: DoorOpen, permission: 'A2.4.view' },
    { label: 'Beds', href: 'masters/beds', icon: BedSingle, permission: 'A2.5.view' },
    { label: 'Bed Categories', href: 'masters/bed-categories', icon: Tag, permission: 'A2.6.view' },
    { label: 'Cost Centers', href: 'masters/cost-centers', icon: Calculator, permission: 'A2.7.view' },
    { label: 'Stores / Locations', href: 'masters/stores', icon: Warehouse, permission: 'A2.8.view' },
    { label: 'Gender', href: 'masters/genders', icon: PersonStanding, permission: 'A4.1.view' },
    { label: 'Title', href: 'masters/titles', icon: BookUser, permission: 'A4.2.view' },
    { label: 'Marital Status', href: 'masters/marital-status', icon: HeartHandshake, permission: 'A4.3.view' },
    { label: 'Blood Group', href: 'masters/blood-groups', icon: Droplets, permission: 'A4.4.view' },
    { label: 'Religion', href: 'masters/religion', icon: Church, permission: 'A4.5.view' },
    { label: 'Occupation', href: 'masters/occupations', icon: Briefcase, permission: 'A4.6.view' },
    { label: 'Education Level', href: 'masters/education-levels', icon: GraduationCap, permission: 'A4.7.view' },
    { label: 'Nationality', href: 'masters/nationalities', icon: Flag, permission: 'A4.8.view' },
    { label: 'Ethnic Group / Tribe', href: 'masters/ethnic-groups', icon: UsersRound, permission: 'A4.9.view' },
    { label: 'Languages', href: 'masters/languages', icon: Languages, permission: 'A4.10.view' },
    { label: 'Locations', href: 'masters/locations', icon: MapPin, permission: 'A4.11.view' },
    { label: 'Relationship Types', href: 'masters/relationship-types', icon: Link2, permission: 'A4.12.view' },
    { label: 'ID Types', href: 'masters/id-types', icon: IdCard, permission: 'A4.13.view' },
    { label: 'Patient Categories', href: 'masters/patient-categories', icon: Tag, permission: 'A4.14.view' },
    { label: 'Referral Sources', href: 'masters/referral-sources', icon: Megaphone, permission: 'A4.15.view' },
    { label: 'Referring Facilities / Doctors', href: 'masters/referring-facilities', icon: Hospital, permission: 'A4.16.view' },
    { label: 'Diagnosis Catalogue (ICD)', href: 'masters/diagnosis-codes', icon: BookMarked, permission: 'A5.5.view' },
    { label: 'Vital Sign Types', href: 'masters/vital-sign-types', icon: HeartPulse, permission: 'A5.9.view' },
    { label: 'Vaccine Catalogue', href: 'masters/vaccines', icon: Syringe, permission: 'A5.13.view' },
    { label: 'Allergens', href: 'masters/allergens', icon: ShieldAlert, permission: 'A5.7.view' },
    { label: 'Reaction Severity', href: 'masters/reaction-severities', icon: TriangleAlert, permission: 'A5.8.view' },
    { label: 'Procedure Catalogue', href: 'masters/procedure-catalogue', icon: Scissors, permission: 'A5.6.view' },
    { label: 'Referral Reasons', href: 'masters/referral-reasons', icon: Share2, permission: 'A5.14.view' },
    { label: 'Certificate Templates', href: 'masters/certificate-templates', icon: Stamp, permission: 'A5.17.view' },
    { label: 'Service Catalogue', href: 'masters/service-items', icon: ListChecks, permission: 'A9.1.view' },
    { label: 'Fee Schedules', href: 'billing/fee-schedules', icon: ReceiptText, permission: 'A9.5.view' },
    { label: 'Insurance Plans', href: 'masters/insurance-plans', icon: ShieldCheck, permission: 'A9.18.view' },
    { label: 'Packages', href: 'masters/packages', icon: Package, permission: 'A9.21.view' },
    { label: 'Chart of Accounts', href: 'masters/gl-accounts', icon: Calculator, permission: 'A9.13.view' },
    { label: 'Fiscal Years / Periods', href: 'masters/fiscal-periods', icon: CalendarDays, permission: 'A9.14.view' },
    { label: 'Expense Categories', href: 'masters/expense-categories', icon: ReceiptText, permission: 'A9.15.view' },
    { label: 'Bank Accounts', href: 'masters/bank-accounts', icon: Wallet, permission: 'A9.12.view' },
    { label: 'Discount Types', href: 'masters/discount-types', icon: BadgePercent, permission: 'A9.9.view' },
    { label: 'Waiver Reasons', href: 'masters/waiver-reasons', icon: HandCoins, permission: 'A9.10.view' },
    { label: 'Refund Reasons', href: 'masters/refund-reasons', icon: Undo2, permission: 'A9.16.view' },
    { label: 'Service Categories', href: 'masters/service-categories', icon: Layers, permission: 'A9.2.view' },
    { label: 'Price Lists', href: 'masters/price-lists', icon: Tag, permission: 'A9.3.view' },
    { label: 'Cashier Counters', href: 'masters/cashier-counters', icon: Store, permission: 'A9.11.view' },
    { label: 'Payment Methods', href: 'settings/payment-methods', icon: CreditCard, permission: 'A9.6.view' },
    { label: 'Payment Gateway', href: 'settings/payment-gateway', icon: Landmark, permission: 'A9.22.view' },
    // A10 — general operations masters + settings.
    { label: 'Vendor Categories', href: 'masters/vendor-categories', icon: Layers, permission: 'A10.7.view' },
    { label: 'Service Points', href: 'masters/service-points', icon: DoorOpen, permission: 'A10.3.view' },
    { label: 'Queue Points', href: 'settings/queue-points', icon: ListOrdered, permission: 'A10.2.view' },
    { label: 'SMS Gateway', href: 'settings/sms-gateway', icon: Send, permission: 'A10.4.view' },
    { label: 'Integration keys', href: 'settings/integration-keys', icon: KeyRound, permission: 'B16.3.view' },
];

const LAB_MASTER_MENU = [
    { label: 'Lab Sections', href: 'masters/lab-sections', icon: LayoutGrid, permission: 'A6.2.view' },
    { label: 'Specimen Types', href: 'masters/specimen-types', icon: TestTube, permission: 'A6.7.view' },
    { label: 'Specimen Containers', href: 'masters/specimen-containers', icon: Container, permission: 'A6.8.view' },
    { label: 'Collection Methods', href: 'masters/collection-methods', icon: Syringe, permission: 'A6.9.view' },
    { label: 'Rejection Reasons', href: 'masters/rejection-reasons', icon: Ban, permission: 'A6.16.view' },
    { label: 'Units of Measure', href: 'masters/units-of-measure', icon: Ruler, permission: 'A6.6.view' },
    { label: 'Lab Tests', href: 'masters/lab-tests', icon: Microscope, permission: 'A6.1.view' },
    { label: 'Test Panels', href: 'masters/lab-panels', icon: Layers, permission: 'A6.3.view' },
    { label: 'Test Parameters', href: 'masters/test-parameters', icon: ListChecks, permission: 'A6.4.view' },
    { label: 'Reference Ranges', href: 'masters/reference-ranges', icon: SlidersHorizontal, permission: 'A6.5.view' },
    { label: 'Lab Analyzers', href: 'masters/lab-analyzers', icon: Cpu, permission: 'A6.10.view' },
    { label: 'Interpretation Templates', href: 'masters/lab-interpretation-templates', icon: FileText, permission: 'A6.15.view' },
    { label: 'External Labs', href: 'masters/external-labs', icon: Building2, permission: 'A6.18.view' },
];

const IMAGING_MENU = [
    { label: 'Imaging Modalities', href: 'masters/imaging-modalities', icon: ScanLine, permission: 'A7.1.view' },
    { label: 'Body Regions', href: 'masters/body-regions', icon: PersonStanding, permission: 'A7.3.view' },
    { label: 'Imaging Tests', href: 'masters/imaging-tests', icon: Bone, permission: 'A7.2.view' },
    { label: 'Report Templates', href: 'masters/imaging-report-templates', icon: FileText, permission: 'A7.4.view' },
    { label: 'Contrast Agents', href: 'masters/contrast-agents', icon: Syringe, permission: 'A7.5.view' },
];

const DRUG_MASTER_MENU = [
    { label: 'Drug Catalogue', href: 'masters/drugs', icon: Pill, permission: 'A8.3.view' },
    { label: 'Item Categories', href: 'masters/item-categories', icon: FolderTree, permission: 'A8.1.view' },
    { label: 'Item Sub-categories', href: 'masters/item-subcategories', icon: ListTree, permission: 'A8.2.view' },
    { label: 'Generic Names', href: 'masters/generic-names', icon: Dna, permission: 'A8.4.view' },
    { label: 'Drug Classes', href: 'masters/drug-classes', icon: Group, permission: 'A8.5.view' },
    { label: 'Manufacturers', href: 'masters/manufacturers', icon: Factory, permission: 'A8.13.view' },
    { label: 'Storage Conditions', href: 'masters/storage-conditions', icon: Thermometer, permission: 'A8.19.view' },
    { label: 'Sig Templates', href: 'masters/sig-templates', icon: MessageSquareText, permission: 'A8.10.view' },
    { label: 'Durations', href: 'masters/durations', icon: CalendarClock, permission: 'A8.11.view' },
    { label: 'UoM Conversions', href: 'masters/uom-conversions', icon: Scale, permission: 'A8.12.view' },
    { label: 'Drug Interactions', href: 'masters/drug-interactions', icon: AlertTriangle, permission: 'A8.15.view' },
    { label: 'Contraindications', href: 'masters/drug-contraindications', icon: ShieldAlert, permission: 'A8.16.view' },
    { label: 'Stock Bins', href: 'masters/stock-bins', icon: Archive, permission: 'A8.21.view' },
    { label: 'Dosage Forms', href: 'masters/dosage-forms', icon: Tablets, permission: 'A8.6.view' },
    { label: 'Routes of Administration', href: 'masters/administration-routes', icon: Route, permission: 'A8.7.view' },
    { label: 'Frequencies', href: 'masters/frequencies', icon: Repeat, permission: 'A8.9.view' },
    { label: 'Adjustment Reasons', href: 'masters/stock-adjustment-reasons', icon: ListChecks, permission: 'A8.22.view' },
    { label: 'Return Reasons', href: 'masters/stock-return-reasons', icon: Undo2, permission: 'A8.23.view' },
];

/** View caps for every report catalogued on /reports — the hub link
 *  shows when the actor holds any of them (each report still gates
 *  itself server-side). Mirrors config/reports.php keys. */
const REPORT_CAPS = [
    'B14.1.view', 'B14.2.view', 'B14.3.view', 'B14.4.view', 'B14.5.view',
    'B14.6.view', 'B14.7.view', 'B14.8.view', 'B14.9.view', 'B14.10.view',
    'B14.11.view', 'B14.12.view', 'B6.7.view', 'B9.9.view', 'B9.10.view',
    'B10.13.view', 'B12.2.view', 'B12.3.view', 'B12.5.view',
    'A1.5.view', 'A1.7.view',
];

const OTHER_MENU = [
    { label: 'Statistics', href: 'statistics', icon: BarChart3, permission: 'B14.11.view' },
    { label: 'Help & Center', href: 'help', icon: HelpCircle },
    { label: 'Users', href: 'users', icon: ShieldCheck, permission: 'A1.1.view' },
    { label: 'Roles', href: 'roles', icon: KeyRound, permission: 'A1.2.view' },
    { label: 'Settings', href: 'settings', icon: Settings, permission: 'A1.6.view' },
    { label: 'Branches', href: 'branches', icon: Network, permission: 'A1.12.view' },
    { label: 'Hospital profile', href: 'settings/hospital-profile', icon: Hospital, permission: 'A1.11.view' },
    { label: 'Number sequences', href: 'settings/number-sequences', icon: ListOrdered, permission: 'A1.9.view' },
    { label: 'Print templates', href: 'settings/print-templates', icon: Printer, permission: 'A1.10.view' },
    { label: 'Notification templates', href: 'settings/notification-templates', icon: Bell, permission: 'A1.8.view' },
    { label: 'Login audit', href: 'login-audit', icon: Activity, permission: 'A1.5.view' },
    { label: 'Audit trail', href: 'audit-trail', icon: FileText, permission: 'A1.7.view' },
    { label: 'Reports', href: 'reports', icon: FileText, permission: REPORT_CAPS },
];

const STORAGE_KEY = 'clinic.sidebar.collapsed';

/** Shared sidebar — dark teal shell with permission-filtered nav sections. */
export function Sidebar({ className }) {
    const { url: currentUrl, props } = usePage();
    const company = props.tenant?.company;
    const { can } = usePermissions();
    const [collapsed, setCollapsed] = useState(
        () => localStorage.getItem(STORAGE_KEY) === '1'
    );
    const base = appBase();
    const currentPath = currentUrl.startsWith(base)
        ? currentUrl.slice(base.length)
        : currentUrl;

    useEffect(() => {
        localStorage.setItem(STORAGE_KEY, collapsed ? '1' : '0');
    }, [collapsed]);

    const visibleItems = (items) =>
        items.filter((item) => {
            const p = item.permission;
            if (!p) return true;
            return Array.isArray(p) ? p.some((slug) => can(slug)) : can(p);
        });

    const NavItem = ({ item }) => {
        const active = currentPath.startsWith(`/${item.href}`);
        const link = (
            <Link
                href={`${base}/${item.href}`}
                className={cn(
                    'flex items-center gap-3 rounded-xl text-sm font-medium transition-colors',
                    collapsed ? 'justify-center px-0 py-2.5' : 'px-3 py-2.5',
                    active
                        ? 'bg-[#17a085] text-white shadow-sm'
                        : 'text-white/70 hover:bg-white/10 hover:text-white'
                )}
            >
                <item.icon className="h-[18px] w-[18px] shrink-0" />
                {!collapsed && <span className="truncate">{item.label}</span>}
            </Link>
        );

        if (!collapsed) return <li key={item.href}>{link}</li>;

        return (
            <li key={item.href}>
                <Tooltip delayDuration={0}>
                    <TooltipTrigger asChild>{link}</TooltipTrigger>
                    <TooltipContent side="right">{item.label}</TooltipContent>
                </Tooltip>
            </li>
        );
    };

    const NavDropdown = ({ label, icon: Icon, items, prefix }) => {
        const visible = visibleItems(items);
        const active = prefix
            ? currentPath.startsWith(prefix)
            : visible.some((i) => currentPath.startsWith(`/${i.href}`));
        const [open, setOpen] = useState(active);
        if (!visible.length) return null;

        if (collapsed) {
            return (
                <div>
                    <div className="mx-2 mb-2 border-t border-white/10" />
                    <ul className="space-y-1">
                        <li>
                            <Tooltip delayDuration={0}>
                                <TooltipTrigger asChild>
                                    <Link
                                        href={`${base}/${visible[0].href}`}
                                        className={cn(
                                            'flex items-center justify-center rounded-xl px-0 py-2.5 text-sm font-medium transition-colors',
                                            active
                                                ? 'bg-[#17a085] text-white shadow-sm'
                                                : 'text-white/70 hover:bg-white/10 hover:text-white'
                                        )}
                                    >
                                        <Icon className="h-[18px] w-[18px] shrink-0" />
                                    </Link>
                                </TooltipTrigger>
                                <TooltipContent side="right">{label}</TooltipContent>
                            </Tooltip>
                        </li>
                    </ul>
                </div>
            );
        }

        return (
            <div>
                <ul className="space-y-1">
                    <li>
                        <button
                            type="button"
                            onClick={() => setOpen((v) => !v)}
                            aria-expanded={open}
                            className={cn(
                                'flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                                active
                                    ? 'bg-white/10 text-white'
                                    : 'text-white/70 hover:bg-white/10 hover:text-white'
                            )}
                        >
                            <Icon className="h-[18px] w-[18px] shrink-0" />
                            <span className="min-w-0 flex-1 truncate text-left">{label}</span>
                            <ChevronDown
                                className={cn('h-4 w-4 shrink-0 transition-transform', open && 'rotate-180')}
                            />
                        </button>
                        {open && (
                            <ul className="mt-1 space-y-0.5">
                                {visible.map((item) => {
                                    const itemActive = currentPath.startsWith(`/${item.href}`);
                                    return (
                                        <li key={item.href}>
                                            <Link
                                                href={`${base}/${item.href}`}
                                                className={cn(
                                                    'flex items-center gap-2.5 truncate rounded-lg py-2 pl-9 pr-3 text-[13px] transition-colors',
                                                    itemActive
                                                        ? 'bg-[#17a085] font-medium text-white shadow-sm'
                                                        : 'text-white/60 hover:bg-white/10 hover:text-white'
                                                )}
                                            >
                                                {item.icon && (
                                                    <item.icon className="h-[15px] w-[15px] shrink-0" />
                                                )}
                                                <span className="truncate">{item.label}</span>
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </li>
                </ul>
            </div>
        );
    };

    const NavSection = ({ label, items }) => {
        const visible = visibleItems(items);
        if (!visible.length) return null;
        return (
            <div>
                {collapsed ? (
                    <div className="mx-2 mb-2 border-t border-white/10" />
                ) : (
                    <p className="mb-2 px-3 text-[10px] font-semibold uppercase tracking-[0.2em] text-white/40">
                        {label}
                    </p>
                )}
                <ul className="space-y-1">
                    {visible.map((item) =>
                        item.children ? (
                            <NavDropdown
                                key={item.href}
                                label={item.label}
                                icon={item.icon}
                                items={item.children}
                                prefix={`/${item.href}`}
                            />
                        ) : (
                            <NavItem key={item.href} item={item} />
                        )
                    )}
                </ul>
            </div>
        );
    };

    return (
        <aside
            className={cn(
                'flex h-full flex-col bg-[#0d4f43] text-white rounded-tr-[1.75rem] transition-[width] duration-200',
                collapsed ? 'w-[4.5rem]' : 'w-60',
                className
            )}
        >
            <div
                className={cn(
                    'flex h-16 items-center gap-2.5 px-5',
                    collapsed && 'justify-center px-0'
                )}
            >
                <span className={cn(
                    'flex h-8 w-8 shrink-0 items-center justify-center rounded-lg',
                    company?.logo_url ? 'bg-white p-0.5' : 'bg-[#17a085]'
                )}>
                    {company?.logo_url ? (
                        <img src={company.logo_url} alt="" className="h-full w-full rounded-md object-contain" />
                    ) : (
                        <HeartPulse className="h-5 w-5 text-white" />
                    )}
                </span>
                {!collapsed && (
                    <>
                        <span className="min-w-0 flex-1 truncate text-xl font-bold tracking-tight"
                            title={company?.name ?? 'Clinic HMS'}>
                            {company?.name ?? 'Clinic HMS'}
                        </span>
                        <button
                            type="button"
                            onClick={() => setCollapsed(true)}
                            className="rounded-lg p-1.5 text-white/60 transition-colors hover:bg-white/10 hover:text-white"
                            aria-label="Collapse sidebar"
                        >
                            <PanelLeftClose className="h-5 w-5" />
                        </button>
                    </>
                )}
            </div>

            <nav className="flex-1 space-y-6 overflow-y-auto px-3 py-4">
                <NavSection label="Menu" items={MAIN_MENU} />
                <div className="space-y-1">
                    <NavDropdown label="Master" icon={Database} items={MASTER_MENU} />
                    <NavDropdown label="Lab Master" icon={FlaskConical} items={LAB_MASTER_MENU} />
                    <NavDropdown label="Imaging" icon={Radiation} items={IMAGING_MENU} />
                    <NavDropdown label="Drug Master" icon={PillBottle} items={DRUG_MASTER_MENU} />
                </div>
                <NavSection label="Other Menu" items={OTHER_MENU} />
            </nav>

            {collapsed && (
                <div className="px-3 pb-4">
                    <button
                        type="button"
                        onClick={() => setCollapsed(false)}
                        className="flex w-full items-center justify-center rounded-xl py-2.5 text-white/60 transition-colors hover:bg-white/10 hover:text-white"
                        aria-label="Expand sidebar"
                    >
                        <PanelLeftOpen className="h-5 w-5" />
                    </button>
                </div>
            )}
        </aside>
    );
}
