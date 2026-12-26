import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import {
    AlertTriangle,
    BookMarked,
    ClipboardList,
    ExternalLink,
    FileSignature,
    FileText,
    HeartPulse,
    Image as ImageIcon,
    Lock,
    Microscope,
    ScanLine,
    Scissors,
    CalendarClock,
    NotebookPen,
    PenLine,
    Pill,
    Printer,
    Send,
    Stamp,
    Stethoscope,
    Syringe,
    Trash2,
    UserRound,
    X,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { EncounterNotes } from '@/src/components/medical/clinical/encounter-notes';
import { LabResultBadge } from '@/src/components/medical/laboratory/lab-result-badge';
import { PriorityBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Checkbox, DatePicker, Input, Textarea } from '@/src/components/ui/inputs';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/src/components/ui/tables';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const DX_TYPE_VARIANTS = { primary: 'info', provisional: 'secondary', differential: 'outline' };



const todayStr = () => new Date().toISOString().slice(0, 10);
const addDays = (iso, n) => {
    const d = new Date(`${iso}T00:00:00`);
    d.setDate(d.getDate() + n);
    return d.toISOString().slice(0, 10);
};

const NOTE_VARIANTS = {
    observation: 'secondary',
    patient_statement: 'info',
    intervention: 'warning',
    handover: 'outline',
    other: 'outline',
};

const KIND_VARIANTS = { injection: 'info', dressing: 'warning', procedure: 'secondary' };

function SoapField({ label, value }) {
    if (!value) return null;
    return (
        <div>
            <dt className="text-[10px] font-medium uppercase tracking-wide text-muted-foreground">{label}</dt>
            <dd className="whitespace-pre-wrap">{value}</dd>
        </div>
    );
}

/** The shared "reason + confirm" box for item/order cancels.
 *  `required` mirrors the endpoint — issued paperwork (referral,
 *  certificate, follow-up) refuses a reason-less cancel. */
function CancelBox({ form, onConfirm, onClose, required = false }) {
    return (
        <div className="mt-3 space-y-2 border-t pt-3">
            <Input
                value={form.data.reason}
                onChange={(e) => form.setData('reason', e.target.value)}
                placeholder={required ? 'Reason (required)' : 'Reason (optional)'}
            />
            <div className="flex gap-2">
                <Button size="sm" variant="destructive" onClick={onConfirm}
                    disabled={form.processing || (required && !form.data.reason?.trim())}>
                    Confirm cancel
                </Button>
                <Button size="sm" variant="outline" onClick={onClose}>Keep</Button>
            </div>
        </div>
    );
}


/** B5.2 — the consultation chart: patient banner + the complete
 *  context rail of everything the lane produced (vitals with
 *  out-of-range flags, notes, procedures, tasks). The work area is
 *  the dock B5.3 SOAP / B5.4 diagnoses / orders plug into — for now
 *  it carries the encounter + the handoff the doctor reads first. */
export default function Consult({ visit, patient, doctor, encounter, context, prescriptionVocab, referralMeta: referralMetaProp, certificateMeta: certMetaProp, followUpMeta: fuMetaProp }) {
    const { auth } = usePage().props;
    const { can } = usePermissions();

    const latestVitals = context.vitals[0] ?? null;
    const outOfRange = latestVitals?.values.filter((v) => v.out_of_range) ?? [];

    // B5.3 — SOAP editor state: 'new' | note.id | null.
    const [finishing, setFinishing] = useState(false);
    const [editing, setEditing] = useState(null);
    const noteForm = useForm({ chief_complaint: '', examination: '', assessment: '', plan: '' });
    const [addendumFor, setAddendumFor] = useState(null);
    const addendumForm = useForm({ note: '' });

    const notes = encounter?.notes ?? [];
    const encounterOpen = Boolean(encounter?.open);

    const startNew = () => {
        noteForm.reset();
        setEditing('new');
    };
    const startEdit = (n) => {
        noteForm.setData({
            chief_complaint: n.chief_complaint ?? '',
            examination: n.examination ?? '',
            assessment: n.assessment ?? '',
            plan: n.plan ?? '',
        });
        setEditing(n.id);
    };
    const cancelEdit = () => {
        setEditing(null);
        noteForm.reset();
        noteForm.clearErrors();
    };
    const saveNote = () => {
        const opts = { preserveScroll: true, onSuccess: cancelEdit };
        if (editing === 'new') {
            noteForm.post(url(`visits/${visit.id}/consult/notes`), opts);
        } else {
            noteForm.put(url(`visits/${visit.id}/consult/notes/${editing}`), opts);
        }
    };
    const signNote = (id) => {
        router.post(url(`visits/${visit.id}/consult/notes/${id}/sign`), {}, { preserveScroll: true });
    };
    const saveAddendum = (id) => {
        addendumForm.post(url(`visits/${visit.id}/consult/notes/${id}/addenda`), {
            preserveScroll: true,
            onSuccess: () => { setAddendumFor(null); addendumForm.reset(); },
        });
    };

    // B5.4 — ICD picker: type → search feed → pick (or free-text escape).
    const [dxQuery, setDxQuery] = useState('');
    const [dxOptions, setDxOptions] = useState([]);
    const [dxSearching, setDxSearching] = useState(false);
    const [dxSelected, setDxSelected] = useState(null);
    const dxForm = useForm({ diagnosis_code_id: '', other_diagnosis: '', type: 'provisional', rank: '', notes: '' });
    const [withdrawFor, setWithdrawFor] = useState(null);
    const withdrawForm = useForm({ reason: '' });

    const diagnoses = encounter?.diagnoses ?? [];
    const activeDx = diagnoses.filter((d) => d.status === 'active');
    const withdrawnDx = diagnoses.filter((d) => d.status === 'withdrawn');

    useEffect(() => {
        const q = dxQuery.trim();
        if (q.length < 2) { setDxOptions([]); return undefined; }
        setDxSearching(true);
        const t = setTimeout(() => {
            fetch(`${url('diagnosis-codes/search')}?q=${encodeURIComponent(q)}`)
                .then((r) => (r.ok ? r.json() : []))
                .then(setDxOptions)
                .catch(() => setDxOptions([]))
                .finally(() => setDxSearching(false));
        }, 250);
        return () => clearTimeout(t);
    }, [dxQuery]);

    const pickDx = (opt) => {
        dxForm.setData((d) => ({
            ...d,
            diagnosis_code_id: opt.id ?? '',
            other_diagnosis: opt.other ? opt.description : '',
        }));
        setDxSelected(opt);
        setDxQuery('');
        setDxOptions([]);
    };
    const clearDx = () => {
        setDxSelected(null);
        dxForm.setData((d) => ({ ...d, diagnosis_code_id: '', other_diagnosis: '' }));
    };
    const addDiagnosis = () => {
        dxForm.post(url(`visits/${visit.id}/consult/diagnoses`), {
            preserveScroll: true,
            onSuccess: () => { setDxSelected(null); setDxQuery(''); dxForm.reset(); },
        });
    };
    const makePrimary = (id) => {
        router.put(url(`visits/${visit.id}/consult/diagnoses/${id}`), { type: 'primary' }, { preserveScroll: true });
    };
    const withdrawDx = (id) => {
        withdrawForm.post(url(`visits/${visit.id}/consult/diagnoses/${id}/withdraw`), {
            preserveScroll: true,
            onSuccess: () => { setWithdrawFor(null); withdrawForm.reset(); },
        });
    };

    // B5.6 — prescription composer: drug search → structured dose →
    // add item; signing runs the C-2 override gate.
    const [drugQuery, setDrugQuery] = useState('');
    const [drugOptions, setDrugOptions] = useState([]);
    const [drugSearching, setDrugSearching] = useState(false);
    const [drugSelected, setDrugSelected] = useState(null);
    const [composerOpen, setComposerOpen] = useState(false);
    const itemForm = useForm({
        drug_id: '', other_drug: '', dose_amount: '', dose_unit: 'mg',
        frequency_id: '', duration_days: '', quantity: '', quantity_unit: 'tab',
        route_id: '', sig: '', diagnosis_id: '',
    });
    const [signFor, setSignFor] = useState(null);
    const signForm = useForm({ overrides: {} });
    const [cancelFor, setCancelFor] = useState(null);
    const cancelForm = useForm({ reason: '' });

    const prescriptions = encounter?.prescriptions ?? [];
    // What the pharmacy will bill — signed Rxs read their posted
    // lines; drafts read the live A8.24 estimate for this patient.
    const rxGrandTotal = prescriptions
        .filter((r) => r.status !== 'cancelled')
        .flatMap((r) => r.items)
        .reduce((s, i) => s + (i.line_total ?? 0), 0);
    const allergenNames = (patient?.allergies ?? []).map((a) => a.allergen);

    // C-3 quantity math — dose per administration × times-per-day ×
    // days. PRN/clock frequencies carry no times_per_day → no auto-qty
    // (the prescriber types it). A manual qty edit wins until the
    // field is cleared or the dose/freq/days change again.
    const freqTimesPerDay = useMemo(() => new Map(
        (prescriptionVocab?.frequencies ?? []).map((f) => [String(f.id), f.times_per_day])
    ), [prescriptionVocab]);
    const [qtyManual, setQtyManual] = useState(false);
    const qtyFormula = (() => {
        const dose = parseFloat(itemForm.data.dose_amount);
        const tpd = freqTimesPerDay.get(String(itemForm.data.frequency_id));
        const days = parseFloat(itemForm.data.duration_days);
        return dose > 0 && tpd > 0 && days > 0 ? { dose, tpd, days, qty: dose * tpd * days } : null;
    })();
    useEffect(() => {
        if (qtyFormula && !qtyManual) {
            itemForm.setData('quantity', String(qtyFormula.qty));
        }
    }, [itemForm.data.dose_amount, itemForm.data.frequency_id, itemForm.data.duration_days]);
    const patientPregnant = (patient?.conditions ?? []).some((c) =>
        /pregnan/i.test(c.name) || /^(O\d|Z3[3-6])/i.test(c.code ?? ''));

    useEffect(() => {
        const q = drugQuery.trim();
        if (q.length < 2) { setDrugOptions([]); return undefined; }
        setDrugSearching(true);
        const t = setTimeout(() => {
            fetch(`${url('drugs/search')}?q=${encodeURIComponent(q)}&patient_id=${patient?.id ?? ''}`)
                .then((r) => (r.ok ? r.json() : []))
                .then(setDrugOptions)
                .catch(() => setDrugOptions([]))
                .finally(() => setDrugSearching(false));
        }, 250);
        return () => clearTimeout(t);
    }, [drugQuery]);

    const pickDrug = (d) => {
        itemForm.setData((f) => ({ ...f, drug_id: d.id, other_drug: '' }));
        setDrugSelected(d);
        setDrugQuery('');
        setDrugOptions([]);
    };
    const pickOtherDrug = (text) => {
        itemForm.setData((f) => ({ ...f, drug_id: '', other_drug: text }));
        setDrugSelected({ name: text, unchecked: true });
        setDrugQuery('');
        setDrugOptions([]);
    };
    const clearDrug = () => {
        setDrugSelected(null);
        itemForm.setData((f) => ({ ...f, drug_id: '', other_drug: '' }));
    };
    const addItem = () => {
        // Pre-flight stock check — the service re-checks server-side (Z-2).
        const qty = parseFloat(itemForm.data.quantity);
        if (drugSelected?.stock != null && Number.isFinite(qty) && qty > drugSelected.stock) {
            itemForm.setError('quantity', `Only ${drugSelected.stock} in stock — reduce the quantity or pick an alternative.`);
            return;
        }
        itemForm.post(url(`visits/${visit.id}/consult/prescriptions/items`), {
            preserveScroll: true,
            onSuccess: () => { setDrugSelected(null); setDrugQuery(''); setQtyManual(false); itemForm.reset(); },
        });
    };
    const removeItem = (id) => {
        router.delete(url(`visits/${visit.id}/consult/prescriptions/items/${id}`), { preserveScroll: true });
    };
    const signRx = (id) => {
        signForm.transform((d) => ({ overrides: d.overrides }));
        signForm.post(url(`visits/${visit.id}/consult/prescriptions/${id}/sign`), {
            preserveScroll: true,
            onSuccess: () => { setSignFor(null); signForm.setData('overrides', {}); },
        });
    };
    const cancelRx = (id) => {
        cancelForm.post(url(`visits/${visit.id}/consult/prescriptions/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); cancelForm.reset(); },
        });
    };

    // B5.7 — lab requisition: multi-test pick → priority + note →
    // one submit; lines cancel individually while still 'ordered'.
    const [labQuery, setLabQuery] = useState('');
    const [labOptions, setLabOptions] = useState([]);
    const [labSearching, setLabSearching] = useState(false);
    const [pickedTests, setPickedTests] = useState([]);
    const [labComposerOpen, setLabComposerOpen] = useState(false);
    const labForm = useForm({ priority: 'routine', clinical_note: '', tests: [] });
    const labCancelForm = useForm({ reason: '' });

    const labOrders = encounter?.lab_orders ?? [];
    // What the requisitions will bill — cancelled orders/lines drop
    // out like cancelled Rxs do in rxGrandTotal.
    const labGrandTotal = labOrders
        .filter((o) => o.status !== 'cancelled')
        .flatMap((o) => o.items)
        .reduce((s, i) => s + (i.status === 'cancelled' ? 0 : (i.price ?? 0)), 0);

    useEffect(() => {
        const q = labQuery.trim();
        if (q.length < 2) { setLabOptions([]); return undefined; }
        setLabSearching(true);
        const t = setTimeout(() => {
            fetch(`${url('lab-tests/search')}?q=${encodeURIComponent(q)}`)
                .then((r) => (r.ok ? r.json() : []))
                .then(setLabOptions)
                .catch(() => setLabOptions([]))
                .finally(() => setLabSearching(false));
        }, 250);
        return () => clearTimeout(t);
    }, [labQuery]);

    const pickTest = (t) => {
        if (pickedTests.some((p) => p.id === t.id)) return;
        setPickedTests((p) => [...p, { ...t, diagnosis_id: '', consent_obtained: false, consent_note: '' }]);
        setLabQuery('');
        setLabOptions([]);
    };
    const dropTest = (id) => setPickedTests((p) => p.filter((t) => t.id !== id));
    const testDx = (id, dx) => setPickedTests((p) => p.map((t) => (t.id === id ? { ...t, diagnosis_id: dx } : t)));
    const testConsent = (id, patch) => setPickedTests((p) => p.map((t) => (t.id === id ? { ...t, ...patch } : t)));
    // C-11 — a consent-required test blocks the order until its flag
    // is recorded; the server enforces the same rule.
    const consentMissing = pickedTests.some((t) => t.consent_required && !t.consent_obtained);
    const submitOrder = () => {
        labForm.transform((d) => ({
            ...d,
            tests: pickedTests.map((t) => ({
                lab_test_id: t.id,
                diagnosis_id: t.diagnosis_id || null,
                consent_obtained: !!t.consent_obtained,
                consent_note: t.consent_note || null,
            })),
        }));
        labForm.post(url(`visits/${visit.id}/consult/lab-orders`), {
            preserveScroll: true,
            onSuccess: () => { setPickedTests([]); setLabComposerOpen(false); labForm.reset(); },
        });
    };
    const cancelLabItem = (id) => {
        labCancelForm.transform((d) => ({ reason: d.reason }));
        labCancelForm.post(url(`visits/${visit.id}/consult/lab-orders/items/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); labCancelForm.reset(); },
        });
    };
    const cancelLabOrder = (id) => {
        labCancelForm.transform((d) => ({ reason: d.reason }));
        labCancelForm.post(url(`visits/${visit.id}/consult/lab-orders/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); labCancelForm.reset(); },
        });
    };

    // B5.8 — imaging requisition: same contract as labs, plus a `side`
    // per study and the contrast/pregnancy flags stamped server-side.
    const [imgQuery, setImgQuery] = useState('');
    const [imgOptions, setImgOptions] = useState([]);
    const [imgSearching, setImgSearching] = useState(false);
    const [pickedStudies, setPickedStudies] = useState([]);
    const [imgComposerOpen, setImgComposerOpen] = useState(false);
    const imgForm = useForm({ priority: 'routine', clinical_note: '', tests: [] });
    const imgCancelForm = useForm({ reason: '' });

    const imagingOrders = encounter?.imaging_orders ?? [];
    // What the requisitions will bill — cancelled orders/lines drop
    // out like the lab/Rx totals above.
    const imgGrandTotal = imagingOrders
        .filter((o) => o.status !== 'cancelled')
        .flatMap((o) => o.items)
        .reduce((s, i) => s + (i.status === 'cancelled' ? 0 : (i.price ?? 0)), 0);

    useEffect(() => {
        const q = imgQuery.trim();
        if (q.length < 2) { setImgOptions([]); return undefined; }
        setImgSearching(true);
        const t = setTimeout(() => {
            fetch(`${url('imaging-tests/search')}?q=${encodeURIComponent(q)}`)
                .then((r) => (r.ok ? r.json() : []))
                .then(setImgOptions)
                .catch(() => setImgOptions([]))
                .finally(() => setImgSearching(false));
        }, 250);
        return () => clearTimeout(t);
    }, [imgQuery]);

    const pickStudy = (t) => {
        if (pickedStudies.some((p) => p.id === t.id)) return;
        setPickedStudies((p) => [...p, { ...t, side: '', diagnosis_id: '' }]);
        setImgQuery('');
        setImgOptions([]);
    };
    const dropStudy = (id) => setPickedStudies((p) => p.filter((t) => t.id !== id));
    const studyField = (id, field, value) =>
        setPickedStudies((p) => p.map((t) => (t.id === id ? { ...t, [field]: value } : t)));
    const submitImaging = () => {
        imgForm.transform((d) => ({
            ...d,
            tests: pickedStudies.map((t) => ({
                imaging_test_id: t.id,
                side: t.side || null,
                diagnosis_id: t.diagnosis_id || null,
            })),
        }));
        imgForm.post(url(`visits/${visit.id}/consult/imaging-orders`), {
            preserveScroll: true,
            onSuccess: () => { setPickedStudies([]); setImgComposerOpen(false); imgForm.reset(); },
        });
    };
    const cancelImgItem = (id) => {
        imgCancelForm.transform((d) => ({ reason: d.reason }));
        imgCancelForm.post(url(`visits/${visit.id}/consult/imaging-orders/items/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); imgCancelForm.reset(); },
        });
    };
    const cancelImgOrder = (id) => {
        imgCancelForm.transform((d) => ({ reason: d.reason }));
        imgCancelForm.post(url(`visits/${visit.id}/consult/imaging-orders/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); imgCancelForm.reset(); },
        });
    };

    // B5.9 — procedure requisition: same contract as imaging, plus a
    // site + anesthesia class per line and a requested-for date.
    const [procQuery, setProcQuery] = useState('');
    const [procOptions, setProcOptions] = useState([]);
    const [procSearching, setProcSearching] = useState(false);
    const [pickedProcs, setPickedProcs] = useState([]);
    const [procComposerOpen, setProcComposerOpen] = useState(false);
    const procForm = useForm({ priority: 'routine', requested_for: '', clinical_note: '', procedures: [] });
    const procCancelForm = useForm({ reason: '' });

    const procedureOrders = encounter?.procedure_orders ?? [];
    // What the requisitions will bill — cancelled orders/lines drop
    // out like the lab/imaging totals above.
    const procGrandTotal = procedureOrders
        .filter((o) => o.status !== 'cancelled')
        .flatMap((o) => o.items)
        .reduce((s, i) => s + (i.status === 'cancelled' ? 0 : (i.price ?? 0)), 0);

    useEffect(() => {
        const q = procQuery.trim();
        if (q.length < 2) { setProcOptions([]); return undefined; }
        setProcSearching(true);
        const t = setTimeout(() => {
            fetch(`${url('procedures/search')}?q=${encodeURIComponent(q)}`)
                .then((r) => (r.ok ? r.json() : []))
                .then(setProcOptions)
                .catch(() => setProcOptions([]))
                .finally(() => setProcSearching(false));
        }, 250);
        return () => clearTimeout(t);
    }, [procQuery]);

    const pickProc = (p) => {
        if (pickedProcs.some((x) => x.id === p.id)) return;
        setPickedProcs((x) => [...x, { ...p, site: '', anesthesia: '', diagnosis_id: '' }]);
        setProcQuery('');
        setProcOptions([]);
    };
    const dropProc = (id) => setPickedProcs((x) => x.filter((p) => p.id !== id));
    const procField = (id, field, value) =>
        setPickedProcs((x) => x.map((p) => (p.id === id ? { ...p, [field]: value } : p)));
    const submitProc = () => {
        procForm.transform((d) => ({
            ...d,
            requested_for: d.requested_for || null,
            procedures: pickedProcs.map((p) => ({
                procedure_id: p.id,
                site: p.site || null,
                anesthesia: p.anesthesia || null,
                diagnosis_id: p.diagnosis_id || null,
            })),
        }));
        procForm.post(url(`visits/${visit.id}/consult/procedure-orders`), {
            preserveScroll: true,
            onSuccess: () => { setPickedProcs([]); setProcComposerOpen(false); procForm.reset(); },
        });
    };
    const cancelProcItem = (id) => {
        procCancelForm.transform((d) => ({ reason: d.reason }));
        procCancelForm.post(url(`visits/${visit.id}/consult/procedure-orders/items/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); procCancelForm.reset(); },
        });
    };
    const cancelProcOrder = (id) => {
        procCancelForm.transform((d) => ({ reason: d.reason }));
        procCancelForm.post(url(`visits/${visit.id}/consult/procedure-orders/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); procCancelForm.reset(); },
        });
    };

    // B5.10 — referral letters: destination pick (catalogue or free
    // text) + specialty/urgency/reason + summary → draft → send (the
    // dx list freezes into the letter) → print.
    const [refQuery, setRefQuery] = useState('');
    const [refOptions, setRefOptions] = useState([]);
    const [refSearching, setRefSearching] = useState(false);
    const [refDest, setRefDest] = useState(null);            // picked referrer row or null
    const [refComposerOpen, setRefComposerOpen] = useState(false);
    const refForm = useForm({
        referrer_id: '', facility_name: '', specialty_id: '',
        urgency: 'routine', referral_reason_id: '', reason: '', clinical_summary: '',
    });
    const refCancelForm = useForm({ reason: '' });

    // B5.11 — certificates / sick notes: pick a template (prefills
    // type + title + body + rest days), edit, issue, print. Issued
    // paperwork is never edited — cancel + issue a corrected one.
    const certificates = encounter?.certificates ?? [];
    const certMeta = certMetaProp ?? { templates: [], types: [] };
    const [certComposerOpen, setCertComposerOpen] = useState(false);
    const certForm = useForm({
        certificate_template_id: '', cert_type: 'sick_leave', title: '',
        body: '', valid_from: '', valid_to: '', attach_diagnoses: false,
    });
    const certCancelForm = useForm({ reason: '' });

    const pickTemplate = (id) => {
        const t = certMeta.templates.find((x) => String(x.id) === String(id));
        certForm.setData((d) => ({
            ...d,
            certificate_template_id: id,
            ...(t ? {
                cert_type: t.cert_type,
                title: t.label,
                body: t.body_template ?? '',
                valid_from: d.valid_from || todayStr(),
                valid_to: t.default_days && !d.valid_to
                    ? addDays(todayStr(), t.default_days - 1)
                    : d.valid_to,
            } : {}),
        }));
    };
    const submitCert = () => {
        certForm.post(url(`visits/${visit.id}/consult/certificates`), {
            preserveScroll: true,
            onSuccess: () => { setCertComposerOpen(false); certForm.reset(); },
        });
    };
    const cancelCert = (id) => {
        certCancelForm.post(url(`visits/${visit.id}/consult/certificates/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); certCancelForm.reset(); },
        });
    };

    // B5.12 — follow-ups: recommend a review (quick interval or a
    // date), then optionally slot it into a real appointment through
    // the B2.x engine (same feed + book path the reception uses).
    const followUps = encounter?.follow_ups ?? [];
    const fuMeta = fuMetaProp ?? { doctors: [] };
    const [fuComposerOpen, setFuComposerOpen] = useState(false);
    const [bookFor, setBookFor] = useState(null);          // follow-up id being slotted
    const [fuSlots, setFuSlots] = useState(null);          // {holiday, slots[]} or null
    const fuForm = useForm({
        review_date: '', interval_days: '', reason: '',
        instructions: '', doctor_profile_id: '',
    });
    const bookForm = useForm({ doctor_profile_id: '', date: '', start_time: '' });
    const fuCancelForm = useForm({ reason: '' });

    const quickPick = (days) => {
        fuForm.setData((d) => ({ ...d, interval_days: days, review_date: addDays(todayStr(), days) }));
    };
    const submitFollowUp = () => {
        fuForm.post(url(`visits/${visit.id}/consult/follow-ups`), {
            preserveScroll: true,
            onSuccess: () => { setFuComposerOpen(false); fuForm.reset(); },
        });
    };
    const openBooker = (f) => {
        setBookFor(f.id);
        setFuSlots(null);
        bookForm.setData({
            doctor_profile_id: f.doctor_profile_id ?? fuMeta.doctors[0]?.id ?? '',
            date: f.review_date ?? '',
            start_time: '',
        });
    };
    useEffect(() => {
        if (!bookFor || !bookForm.data.doctor_profile_id || !bookForm.data.date) return undefined;
        let stale = false;
        fetch(`${url('follow-ups/slots')}?doctor_profile_id=${bookForm.data.doctor_profile_id}&date=${bookForm.data.date}`)
            .then((r) => (r.ok ? r.json() : null))
            .then((j) => { if (!stale) setFuSlots(j); })
            .catch(() => { if (!stale) setFuSlots(null); });
        return () => { stale = true; };
    }, [bookFor, bookForm.data.doctor_profile_id, bookForm.data.date]);
    const bookFollowUp = (id) => {
        bookForm.post(url(`visits/${visit.id}/consult/follow-ups/${id}/book`), {
            preserveScroll: true,
            onSuccess: () => { setBookFor(null); bookForm.reset(); setFuSlots(null); },
        });
    };
    const cancelFollowUp = (id) => {
        fuCancelForm.post(url(`visits/${visit.id}/consult/follow-ups/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); fuCancelForm.reset(); },
        });
    };

    const referralLetters = encounter?.referral_letters ?? [];
    const referralMeta = referralMetaProp ?? { specialties: [], reasons: [] };

    useEffect(() => {
        const q = refQuery.trim();
        if (q.length < 2) { setRefOptions([]); return undefined; }
        setRefSearching(true);
        const t = setTimeout(() => {
            fetch(`${url('referrers/search')}?q=${encodeURIComponent(q)}`)
                .then((r) => (r.ok ? r.json() : []))
                .then(setRefOptions)
                .catch(() => setRefOptions([]))
                .finally(() => setRefSearching(false));
        }, 250);
        return () => clearTimeout(t);
    }, [refQuery]);

    const pickDest = (r) => {
        setRefDest(r);
        refForm.setData('referrer_id', r.id);
        refForm.setData('facility_name', '');
        setRefQuery('');
        setRefOptions([]);
    };
    const submitLetter = () => {
        refForm.post(url(`visits/${visit.id}/consult/referral-letters`), {
            preserveScroll: true,
            onSuccess: () => { setRefDest(null); setRefComposerOpen(false); refForm.reset(); },
        });
    };
    const sendLetter = (id) => {
        router.post(url(`visits/${visit.id}/consult/referral-letters/${id}/send`), {}, { preserveScroll: true });
    };
    const cancelLetter = (id) => {
        refCancelForm.transform((d) => ({ reason: d.reason }));
        refCancelForm.post(url(`visits/${visit.id}/consult/referral-letters/${id}/cancel`), {
            preserveScroll: true,
            onSuccess: () => { setCancelFor(null); refCancelForm.reset(); },
        });
    };

    return (
        <AppLayout
            title={patient?.name ?? 'Consultation'}
            description={`${visit.visit_number} · ${visit.token ? `token ${visit.token} · ` : ''}${String(visit.status).replace('_', ' ')}`}
            breadcrumbs={[{ label: 'Consultations', href: url('consultations') }, { label: visit.visit_number }]}
        >

            {/* ── Patient banner — C-1 identification up front ── */}
            <div className="mb-4 rounded-lg border bg-white p-5 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex items-center gap-3">
                        <span className="flex h-11 w-11 items-center justify-center rounded-full bg-teal-100 text-teal-700">
                            <UserRound className="h-6 w-6" />
                        </span>
                        <div>
                            <div className="flex items-center gap-2">
                                {can('B1.3.view') ? (
                                    <Link href={url(`patients/${patient?.id}`)} className="text-lg font-semibold text-teal-700 hover:underline">
                                        {patient?.name}
                                    </Link>
                                ) : (
                                    <span className="text-lg font-semibold">{patient?.name}</span>
                                )}
                                <PriorityBadge priority={visit.priority} />
                            </div>
                            <div className="text-xs text-muted-foreground">
                                {patient?.mrn}
                                {patient?.sex ? ` · ${patient.sex}` : ''}
                                {patient?.age ? ` · ${patient.age}` : ''}
                                {patient?.blood_group ? ` · ${patient.blood_group}` : ''}
                                {` · ${visit.visit_number}`}
                                {visit.arrived_at ? ` · arrived ${visit.arrived_at}` : ''}
                            </div>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="secondary">{String(visit.visit_type ?? '').replace('_', ' ')}</Badge>
                        <Badge variant={visit.status === 'in_consultation' ? 'info' : 'outline'}>
                            {String(visit.status).replace('_', ' ')}
                        </Badge>
                        {doctor && <Badge variant="outline">Dr: {doctor}</Badge>}
                        {can('B5.13.view') && patient?.id && (
                            <Button variant="outline" size="sm" asChild>
                                <a href={url(`patients/timeline?patient=${patient.id}`)} target="_blank" rel="noreferrer">Timeline</a>
                            </Button>
                        )}
                        {can('B5.15.view') && patient?.id && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={url(`patients/${patient.id}/vaccinations`)}>Vaccinations</Link>
                            </Button>
                        )}
                        {can('B5.14.view') && patient?.id && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={url(`patients/${patient.id}/flowsheets`)}>Flowsheets</Link>
                            </Button>
                        )}
                        {encounterOpen && can('B5.2.edit') && (
                            <Button size="sm"
                                disabled={finishing}
                                onClick={() => {
                                    if (confirm(`Finish this consultation? ${visit.visit_number} will be completed and the chart locks.`)) {
                                        setFinishing(true);
                                        router.post(url(`visits/${visit.id}/consult/finish`), {}, {
                                            onFinish: () => setFinishing(false),
                                        });
                                    }
                                }}>
                                Finish consultation
                            </Button>
                        )}
                        <Button variant="outline" size="sm" asChild>
                            <Link href={url('consultations')}>← Worklist</Link>
                        </Button>
                    </div>
                </div>

                {/* C-1/C-2 — the permanent safety lists on the chart banner. */}
                {patient?.allergies?.length > 0 && (
                    <div className="mt-3 flex items-start gap-2 rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                        <span>
                            <strong>ALLERGIES:</strong>{' '}
                            {patient.allergies.map((a) =>
                                `${a.allergen}${a.severity ? ` (${a.severity})` : ''}${a.reaction ? ` — ${a.reaction}` : ''}`
                            ).join(' · ')}
                        </span>
                    </div>
                )}
                {patient?.conditions?.length > 0 && (
                    <div className="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                        <span className="font-medium text-muted-foreground">Chronic:</span>
                        {patient.conditions.map((c) => (
                            <Badge key={c.name} variant={c.status === 'active' ? 'warning' : 'secondary'}>
                                {c.name}{c.status === 'controlled' ? ' (controlled)' : ''}
                            </Badge>
                        ))}
                    </div>
                )}
                {patient && can('B5.5.view') && (
                    <div className="mt-2">
                        <Link href={url(`patients/${patient.id}/allergies`)}
                            className="text-xs text-teal-700 hover:underline">
                            Manage allergies &amp; conditions →
                        </Link>
                    </div>
                )}
            </div>

            <div className="grid grid-cols-1 gap-6">
                {/* ── Work area — the dock the B5.3+ slices fill ── */}
                <div className="space-y-6">
                    <Section title="Encounter" icon={Stethoscope} empty="No encounter opened yet — Start the patient from the worklist.">
                        {encounter && (
                            <div className="flex flex-wrap items-center gap-3 text-sm">
                                <Badge variant={encounter.open ? 'info' : 'secondary'}>
                                    {encounter.open ? 'open' : 'closed'} · {encounter.type}
                                </Badge>
                                <span className="text-muted-foreground">
                                    opened {formatDateTime(encounter.started_at)}
                                    {encounter.started_by ? ` by ${encounter.started_by}` : ''}
                                    {encounter.doctor ? ` · ${encounter.doctor}` : ''}
                                    {encounter.ended_at ? ` — closed ${formatDateTime(encounter.ended_at)}` : ''}
                                </span>
                            </div>
                        )}
                    </Section>

                    {/* What the lanes produced before the doctor sits
                        down — vitals, nursing notes, treatment room
                        and nursing tasks in one row. */}
                    <div className="grid items-start gap-6 sm:grid-cols-2 xl:grid-cols-4">
                        <Section title="Vitals" icon={HeartPulse} count={context.vitals.length} empty="No vitals recorded.">
                            {latestVitals && (
                                <div className="space-y-3">
                                    {outOfRange.length > 0 && (
                                        <div className="flex items-start gap-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                            <span>{outOfRange.length} value(s) out of range — latest set.</span>
                                        </div>
                                    )}
                                    <div className="grid grid-cols-2 gap-2">
                                        {latestVitals.values.map((v) => (
                                            <div key={v.name}
                                                className={cn('rounded border px-2 py-1.5',
                                                    v.out_of_range ? 'border-red-200 bg-red-50' : 'bg-slate-50')}>
                                                <div className="text-[10px] text-muted-foreground">{v.name}</div>
                                                <div className={cn('text-sm font-medium', v.out_of_range && 'text-red-700')}>
                                                    {v.display}{v.unit ? ` ${v.unit}` : ''}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                    <div className="text-[10px] text-muted-foreground">
                                        {formatDateTime(latestVitals.taken_at)}{latestVitals.taken_by ? ` · ${latestVitals.taken_by}` : ''}
                                    </div>
                                    {context.vitals.length > 1 && (
                                        <p className="text-[10px] text-muted-foreground">
                                            +{context.vitals.length - 1} earlier reading set(s) this visit
                                        </p>
                                    )}
                                </div>
                            )}
                            {!latestVitals && (
                                <p className="text-xs text-muted-foreground">No vitals recorded.</p>
                            )}
                            {/* Mid-consult re-measure — the B4.1 form opens
                                for the same visit while it's live. */}
                            {encounterOpen && can('B4.1.create') && (
                                <Button size="sm" variant="outline" className="mt-3 w-full" asChild>
                                    <Link href={url(`visits/${visit.id}/vitals`)}>Record vitals</Link>
                                </Button>
                            )}
                        </Section>

                        <Section title="Nursing notes" icon={NotebookPen} count={context.notes.length} empty="No notes yet.">
                            <div className="space-y-2">
                                {context.notes.map((n) => (
                                    <div key={n.id} className="rounded border px-2.5 py-2 text-xs">
                                        <div className="mb-1 flex items-center justify-between gap-2">
                                            <Badge variant={NOTE_VARIANTS[n.category] ?? 'outline'} className="text-[10px]">
                                                {String(n.category).replace('_', ' ')}
                                            </Badge>
                                            <span className="text-[10px] text-muted-foreground">{formatDateTime(n.at)}</span>
                                        </div>
                                        <p>{n.note}</p>
                                        {n.author && <p className="mt-1 text-[10px] text-muted-foreground">{n.author}</p>}
                                    </div>
                                ))}
                            </div>
                        </Section>

                        <Section title="Treatment room" icon={Syringe} count={context.procedures.length} empty="Nothing recorded.">
                            <div className="space-y-2">
                                {context.procedures.map((p) => (
                                    <div key={p.id} className="rounded border px-2.5 py-2 text-xs">
                                        <div className="mb-1 flex items-center justify-between gap-2">
                                            <Badge variant={KIND_VARIANTS[p.kind] ?? 'outline'} className="text-[10px]">{p.kind}</Badge>
                                            <span className="text-[10px] text-muted-foreground">{formatDateTime(p.done_at)}</span>
                                        </div>
                                        <p>{p.summary}</p>
                                        {p.outcome && <p className="mt-1 italic text-muted-foreground">outcome: {p.outcome}</p>}
                                    </div>
                                ))}
                            </div>
                        </Section>

                        <Section title="Nursing tasks" icon={ClipboardList} count={context.tasks.length} empty="None raised.">
                            <div className="space-y-2">
                                {context.tasks.map((t) => (
                                    <div key={t.id} className="rounded border px-2.5 py-2 text-xs">
                                        <div className="flex items-start justify-between gap-2">
                                            <p className="flex-1">{t.task}</p>
                                            <Badge
                                                variant={t.status === 'pending' ? (t.overdue ? 'destructive' : 'info') : 'outline'}
                                                className="text-[10px]"
                                            >
                                                {t.status}{t.overdue ? ' — overdue' : ''}
                                            </Badge>
                                        </div>
                                        <div className="mt-1 text-[10px] text-muted-foreground">
                                            {t.due_at ? `due ${t.due_at}` : ''}
                                            {t.done_by ? ` · ${t.done_by}` : ''}
                                        </div>
                                        {t.completion_note && (
                                            <p className="mt-1 italic text-muted-foreground">{t.completion_note}</p>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </Section>
                    </div>

                    <Section title="Presenting complaint & triage" icon={FileText} empty="No complaint recorded at check-in.">
                        <dl className="space-y-3 text-sm">
                            {visit.complaint && (
                                <div>
                                    <dt className="text-xs font-medium text-muted-foreground">Complaint (check-in)</dt>
                                    <dd className="italic">“{visit.complaint}”</dd>
                                </div>
                            )}
                            {visit.priority && (
                                <div>
                                    <dt className="text-xs font-medium text-muted-foreground">
                                        Triage priority — {visit.priority}
                                        {visit.priority_set_by ? ` (assessed by ${visit.priority_set_by})` : ''}
                                    </dt>
                                    {visit.priority_note && <dd>{visit.priority_note}</dd>}
                                </div>
                            )}
                            {visit.triage_note && (
                                <div>
                                    <dt className="text-xs font-medium text-muted-foreground">Triage handoff note</dt>
                                    <dd className="rounded bg-teal-50/70 px-2 py-1 text-teal-800">{visit.triage_note}</dd>
                                </div>
                            )}
                        </dl>
                    </Section>

                    {/* B5.3 — the SOAP note workspace: draft → sign →
                        final; final notes take addenda only (C-5). */}
                    <Section title="Clinical notes (SOAP)" icon={FileSignature} count={notes.length || null}>
                        {!can('B5.3.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view clinical notes.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                <div className="flex items-center justify-between gap-2">
                                    {encounterOpen && can('B5.3.create') && editing === null ? (
                                        <Button size="sm" variant="outline" onClick={startNew}>
                                            <PenLine className="mr-1.5 h-3.5 w-3.5" /> New note
                                        </Button>
                                    ) : <span />}
                                    {!encounterOpen && (
                                        <p className="text-xs text-muted-foreground">
                                            Encounter closed — drafts can still be signed; new notes can't be opened.
                                        </p>
                                    )}
                                </div>

                                {editing === 'new' && (
                                    <div className="rounded-md border border-teal-200 bg-teal-50/40 p-4">
                                        <EncounterNotes
                                            data={noteForm.data}
                                            errors={noteForm.errors}
                                            onChange={(k, v) => noteForm.setData(k, v)}
                                        />
                                        <div className="mt-3 flex items-center gap-2">
                                            <Button size="sm" onClick={saveNote} disabled={noteForm.processing}>Save draft</Button>
                                            <Button size="sm" variant="outline" onClick={cancelEdit}>Cancel</Button>
                                        </div>
                                    </div>
                                )}

                                {notes.length === 0 && editing !== 'new' && (
                                    <p className="text-xs text-muted-foreground">No notes yet.</p>
                                )}

                                {notes.map((n) => {
                                    const mine = n.author_id === auth?.user?.id;
                                    const editable = n.status === 'draft' && mine && encounterOpen;
                                    const signable = n.status === 'draft' && mine;

                                    if (editing === n.id) {
                                        return (
                                            <div key={n.id} className="rounded-md border border-teal-200 bg-teal-50/40 p-4">
                                                <EncounterNotes
                                                    data={noteForm.data}
                                                    errors={noteForm.errors}
                                                    onChange={(k, v) => noteForm.setData(k, v)}
                                                />
                                                <div className="mt-3 flex items-center gap-2">
                                                    <Button size="sm" onClick={saveNote} disabled={noteForm.processing}>Update draft</Button>
                                                    <Button size="sm" variant="outline" onClick={cancelEdit}>Cancel</Button>
                                                </div>
                                            </div>
                                        );
                                    }

                                    return (
                                        <article key={n.id}
                                            className={cn('rounded-md border p-4',
                                                n.status === 'final' ? 'border-emerald-200' : 'border-amber-200 bg-amber-50/30')}>
                                            <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge variant={n.status === 'final' ? 'success' : 'warning'} className="text-[10px]">
                                                        {n.status === 'final' ? 'signed' : 'draft'}
                                                    </Badge>
                                                    <span className="text-xs font-medium">{n.author}</span>
                                                    <span className="text-[10px] text-muted-foreground">
                                                        {formatDateTime(n.created_at)}
                                                        {n.updated_at !== n.created_at ? ` · edited ${formatDateTime(n.updated_at)}` : ''}
                                                    </span>
                                                </div>
                                                <div className="flex gap-1.5">
                                                    {editable && can('B5.3.edit') && (
                                                        <Button size="sm" variant="outline" onClick={() => startEdit(n)}>
                                                            <PenLine className="mr-1 h-3 w-3" /> Edit
                                                        </Button>
                                                    )}
                                                    {signable && can('B5.3.edit') && (
                                                        <Button size="sm" onClick={() => signNote(n.id)}>
                                                            <FileSignature className="mr-1 h-3 w-3" /> Sign &amp; finalise
                                                        </Button>
                                                    )}
                                                </div>
                                            </header>

                                            <dl className="space-y-2 text-sm">
                                                <SoapField label="Chief complaint" value={n.chief_complaint} />
                                                <SoapField label="Examination" value={n.examination} />
                                                <SoapField label="Assessment" value={n.assessment} />
                                                <SoapField label="Plan" value={n.plan} />
                                            </dl>

                                            {n.status === 'final' && n.signed_by && (
                                                <p className="mt-2 text-[10px] text-emerald-700">
                                                    Signed by {n.signed_by} · {formatDateTime(n.signed_at)}
                                                </p>
                                            )}
                                            {n.status === 'draft' && !mine && (
                                                <p className="mt-2 text-[10px] text-amber-700">
                                                    Draft by {n.author} — only the author can edit or sign it.
                                                </p>
                                            )}

                                            {n.addenda.length > 0 && (
                                                <div className="mt-3 space-y-1.5 border-t pt-2">
                                                    {n.addenda.map((a) => (
                                                        <div key={a.id}
                                                            className="rounded border-l-2 border-amber-400 bg-amber-50/60 px-2.5 py-1.5 text-xs">
                                                            <span className="font-medium">Addendum</span> — {a.note}
                                                            <span className="block text-[10px] text-muted-foreground">
                                                                {a.author} · {formatDateTime(a.at)}
                                                            </span>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}

                                            {n.status === 'final' && can('B5.3.create') && (
                                                addendumFor === n.id ? (
                                                    <div className="mt-3 space-y-2 border-t pt-3">
                                                        <Textarea
                                                            rows={2}
                                                            value={addendumForm.data.note}
                                                            onChange={(e) => addendumForm.setData('note', e.target.value)}
                                                            placeholder="Correction or clarification appended to the signed note…"
                                                        />
                                                        {addendumForm.errors.note && (
                                                            <p className="text-xs text-red-600">{addendumForm.errors.note}</p>
                                                        )}
                                                        <div className="flex gap-2">
                                                            <Button size="sm" onClick={() => saveAddendum(n.id)}
                                                                disabled={addendumForm.processing}>
                                                                Save addendum
                                                            </Button>
                                                            <Button size="sm" variant="outline"
                                                                onClick={() => setAddendumFor(null)}>Cancel</Button>
                                                        </div>
                                                    </div>
                                                ) : (
                                                    <Button size="sm" variant="ghost" className="mt-2 -ml-2 text-xs"
                                                        onClick={() => { setAddendumFor(n.id); addendumForm.reset(); }}>
                                                        + Add addendum
                                                    </Button>
                                                )
                                            )}
                                        </article>
                                    );
                                })}
                            </div>
                        )}
                    </Section>

                    {/* B5.4 — the diagnosis list: ICD-coded or free-text,
                        primary/provisional/differential; withdrawn rows
                        stay on the record (D-7). */}
                    <Section title="Diagnoses" icon={BookMarked} count={activeDx.length || null}>
                        {!can('B5.4.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view diagnoses.
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {activeDx.some((d) => d.notifiable) && (
                                    <div className="flex items-start gap-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                                        <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                        <span>A notifiable disease is on this list — the surveillance workflow applies (C-7).</span>
                                    </div>
                                )}

                                {activeDx.map((d) => (
                                    <div key={d.id} className="rounded border px-3 py-2">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <Badge variant={DX_TYPE_VARIANTS[d.type] ?? 'outline'} className="text-[10px]">
                                                        {d.type}
                                                    </Badge>
                                                    <span className="text-sm font-medium">{d.label}</span>
                                                    {d.notifiable && (
                                                        <Badge variant="destructive" className="text-[10px]">notifiable</Badge>
                                                    )}
                                                </div>
                                                {d.notes && <p className="mt-0.5 text-xs text-muted-foreground">{d.notes}</p>}
                                                <p className="mt-0.5 text-[10px] text-muted-foreground">
                                                    {d.entered_by} · {formatDateTime(d.created_at)}
                                                </p>
                                            </div>
                                            {encounterOpen && can('B5.4.edit') && withdrawFor !== d.id && (
                                                <div className="flex gap-1">
                                                    {d.type !== 'primary' && (
                                                        <Button size="sm" variant="ghost" className="h-7 text-xs"
                                                            onClick={() => makePrimary(d.id)}>
                                                            Make primary
                                                        </Button>
                                                    )}
                                                    <Button size="sm" variant="ghost" className="h-7 text-xs text-red-600"
                                                        onClick={() => setWithdrawFor(d.id)}>
                                                        Withdraw
                                                    </Button>
                                                </div>
                                            )}
                                        </div>
                                        {withdrawFor === d.id && (
                                            <div className="mt-2 space-y-2 border-t pt-2">
                                                <Input
                                                    value={withdrawForm.data.reason}
                                                    onChange={(e) => withdrawForm.setData('reason', e.target.value)}
                                                    placeholder="Reason (optional) — e.g. ruled out by lab"
                                                />
                                                <div className="flex gap-2">
                                                    <Button size="sm" variant="destructive" onClick={() => withdrawDx(d.id)}
                                                        disabled={withdrawForm.processing}>
                                                        Confirm withdraw
                                                    </Button>
                                                    <Button size="sm" variant="outline" onClick={() => setWithdrawFor(null)}>Cancel</Button>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                ))}

                                {withdrawnDx.length > 0 && (
                                    <div className="space-y-1.5 border-t pt-2">
                                        {withdrawnDx.map((d) => (
                                            <div key={d.id} className="rounded border border-dashed px-3 py-1.5 text-xs text-muted-foreground">
                                                <span className="line-through">{d.label}</span>
                                                {' '}— withdrawn{d.withdrawn_reason ? `: ${d.withdrawn_reason}` : ''}
                                                {d.withdrawn_by ? ` (${d.withdrawn_by})` : ''}
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {activeDx.length === 0 && withdrawnDx.length === 0 && (
                                    <p className="text-xs text-muted-foreground">No diagnoses recorded yet.</p>
                                )}

                                {encounterOpen && can('B5.4.create') && (
                                    <div className="space-y-2 rounded-md border border-dashed p-3">
                                        <div className="text-xs font-medium text-muted-foreground">Add diagnosis</div>
                                        {dxSelected ? (
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant="secondary" className="gap-1">
                                                    {dxSelected.code ? `${dxSelected.code} — ` : ''}{dxSelected.description}
                                                    {dxSelected.notifiable && <span className="text-red-600"> ⚑</span>}
                                                </Badge>
                                                <button type="button" onClick={clearDx}
                                                    className="text-muted-foreground hover:text-foreground">
                                                    <X className="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        ) : (
                                            <div>
                                                <Input
                                                    value={dxQuery}
                                                    onChange={(e) => setDxQuery(e.target.value)}
                                                    placeholder="Search ICD-10 code or name…"
                                                />
                                                {dxOptions.length > 0 && (
                                                    <ul className="mt-1 max-h-40 overflow-y-auto rounded border">
                                                        {dxOptions.map((o) => (
                                                            <li key={o.id}>
                                                                <button type="button" onClick={() => pickDx(o)}
                                                                    className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                                    <span className="font-mono font-medium">{o.code}</span>{' '}
                                                                    {o.description}
                                                                    {o.notifiable && <span className="text-red-600"> ⚑</span>}
                                                                </button>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                )}
                                                {dxQuery.trim().length >= 2 && !dxSearching && dxOptions.length === 0 && (
                                                    <button type="button"
                                                        onClick={() => pickDx({ other: true, description: dxQuery.trim() })}
                                                        className="mt-1.5 text-xs text-teal-700 underline">
                                                        Add “{dxQuery.trim()}” as unlisted diagnosis
                                                    </button>
                                                )}
                                            </div>
                                        )}
                                        <div className="flex flex-wrap items-center gap-2">
                                            <SearchableSelect value={dxForm.data.type} className="w-36"
                                                onChange={(v) => dxForm.setData('type', v)}
                                                options={['provisional', 'primary', 'differential']} />
                                            <Input className="w-28" value={dxForm.data.notes}
                                                onChange={(e) => dxForm.setData('notes', e.target.value)}
                                                placeholder="Note (optional)" />
                                            <Button size="sm" onClick={addDiagnosis}
                                                disabled={!dxSelected || dxForm.processing}>
                                                Record
                                            </Button>
                                        </div>
                                        {(dxForm.errors.diagnosis_code_id || dxForm.errors.other_diagnosis || dxForm.errors.type) && (
                                            <p className="text-xs text-red-600">
                                                {dxForm.errors.diagnosis_code_id || dxForm.errors.other_diagnosis || dxForm.errors.type}
                                            </p>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.6 — the prescription document: structured
                        doses (C-3), C-2 flags stamped on items, sign
                        demands reasoned overrides, signed → B8 queue. */}
                    <Section title="Prescriptions" icon={Pill} count={prescriptions.length || null}>
                        {!can('B5.6.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view prescriptions.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {prescriptions.map((rx) => {
                                    const mineDraft = rx.status === 'draft' && rx.prescriber_id === auth?.user?.id;
                                    const flaggedItems = rx.items.filter((i) => (i.allergy_conflict || i.pregnancy_flag || i.unchecked || i.interaction_flag || i.contraindication_flag) && !i.override_reason);
                                    const signing = signFor === rx.id;
                                    return (
                                        <article key={rx.id}
                                            className={cn('rounded-md border p-4',
                                                rx.status === 'signed' ? 'border-emerald-200'
                                                    : rx.status === 'cancelled' ? 'border-dashed opacity-75'
                                                    : 'border-amber-200 bg-amber-50/30')}>
                                            <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge variant={rx.status === 'signed' ? 'success' : rx.status === 'cancelled' ? 'destructive' : rx.status === 'dispensed' ? 'secondary' : 'warning'}
                                                        className="text-[10px]">
                                                        {rx.status === 'signed' ? 'signed — pharmacy' : rx.status}
                                                    </Badge>
                                                    <span className="text-xs font-medium">Rx #{rx.id}</span>
                                                    <span className="text-[10px] text-muted-foreground">{rx.prescriber}</span>
                                                    {rx.signed_at && (
                                                        <span className="text-[10px] text-muted-foreground">
                                                            · signed {formatDateTime(rx.signed_at)}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="flex gap-1.5">
                                                    {rx.status === 'signed' && (
                                                        <Button size="sm" variant="outline" asChild>
                                                            <a href={url(`prescriptions/${rx.id}/print`)} target="_blank" rel="noreferrer">
                                                                <Printer className="mr-1 h-3 w-3" /> Print
                                                            </a>
                                                        </Button>
                                                    )}
                                                    {rx.status === 'signed' && can('B5.6.edit') && cancelFor !== rx.id && (
                                                        <Button size="sm" variant="ghost" className="text-red-600"
                                                            onClick={() => setCancelFor(rx.id)}>Cancel</Button>
                                                    )}
                                                    {mineDraft && can('B5.6.edit') && rx.items.length > 0 && !signing && (
                                                        <Button size="sm" onClick={() => {
                                                            if (flaggedItems.length > 0) { setSignFor(rx.id); } else { signRx(rx.id); }
                                                        }}>
                                                            <FileSignature className="mr-1 h-3 w-3" /> Sign &amp; send
                                                        </Button>
                                                    )}
                                                </div>
                                            </header>

                                            {rx.status === 'cancelled' && (
                                                <p className="mb-2 text-[10px] text-red-700">
                                                    Cancelled by {rx.cancelled_by}{rx.cancelled_reason ? ` — ${rx.cancelled_reason}` : ''}
                                                </p>
                                            )}

                                            {/* The structured script — one row per line, columns
                                                read exactly like the entry row below. */}
                                            <Table className="min-w-[820px]">
                                                <TableHeader>
                                                    <TableRow className="text-[10px] uppercase tracking-wide">
                                                        <TableHead className="h-8 px-2">Medicine</TableHead>
                                                        <TableHead className="h-8 px-2">Dose</TableHead>
                                                        <TableHead className="h-8 px-2">Measure</TableHead>
                                                        <TableHead className="h-8 px-2">Freq</TableHead>
                                                        <TableHead className="h-8 px-2">Days</TableHead>
                                                        <TableHead className="h-8 px-2">Qty</TableHead>
                                                        <TableHead className="h-8 px-2">Route</TableHead>
                                                        <TableHead className="h-8 px-2">Instructions</TableHead>
                                                        <TableHead className="h-8 px-2 text-right">Price</TableHead>
                                                        <TableHead className="h-8 px-2 text-right">Total</TableHead>
                                                        <TableHead className="h-8 w-9" />
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {rx.items.map((i) => (
                                                        <TableRow key={i.id} className="align-top">
                                                            <TableCell className="px-2 py-2">
                                                                <div className="flex flex-wrap items-center gap-1.5">
                                                                    <span className="font-medium">{i.drug}</span>
                                                                    {i.controlled && <Badge variant="destructive" className="text-[10px]">controlled</Badge>}
                                                                    {i.allergy_conflict && <Badge variant="destructive" className="text-[10px]">⚠ allergy</Badge>}
                                                                    {i.pregnancy_flag && <Badge variant="warning" className="text-[10px]">pregnancy caution</Badge>}
                                                                    {i.unchecked && <Badge variant="outline" className="text-[10px]">unlisted</Badge>}
                                                                    {i.interaction_flag && <Badge variant="destructive" className="text-[10px]" title={i.interaction_note}>⚠ interacts</Badge>}
                                                                    {i.contraindication_flag && <Badge variant="destructive" className="text-[10px]" title={i.contraindication_note}>⚠ contraindicated</Badge>}
                                                                </div>
                                                                {i.indication && (
                                                                    <div className="mt-0.5 text-[10px] text-muted-foreground">for {i.indication}</div>
                                                                )}
                                                                {/* B8 read-back — what actually left the shelf. */}
                                                                {i.dispensed_qty > 0 && (
                                                                    <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[10px]">
                                                                        <Badge variant={i.dispensed?.status === 'returned' ? 'outline' : 'success'} className="text-[10px]">
                                                                            dispensed {i.dispensed_qty}/{i.quantity}
                                                                        </Badge>
                                                                        {i.dispensed?.substituted && (
                                                                            <Badge variant="warning" className="text-[10px]">
                                                                                → {i.dispensed.drug}
                                                                            </Badge>
                                                                        )}
                                                                        {i.dispensed?.status === 'returned' && (
                                                                            <span className="text-red-700">returned</span>
                                                                        )}
                                                                        {i.dispensed?.counselling_note && (
                                                                            <span className="text-muted-foreground">· {i.dispensed.counselling_note}</span>
                                                                        )}
                                                                    </div>
                                                                )}
                                                                {i.override_reason && (
                                                                    <div className="mt-0.5 text-[10px] text-amber-700">
                                                                        Override: {i.override_reason}
                                                                    </div>
                                                                )}
                                                            </TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2">{i.dose_amount ?? '—'}</TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2">{i.dose_unit}</TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2">{i.frequency ?? '—'}</TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2 text-center">{i.duration_days}</TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2">{i.quantity} {i.quantity_unit}</TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2">{i.route ?? '—'}</TableCell>
                                                            <TableCell className="px-2 py-2">{i.sig || '—'}</TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2 text-right tabular-nums">
                                                                {i.unit_price != null
                                                                    ? formatCurrency(i.unit_price)
                                                                    : <span className="text-[10px] text-amber-700">unpriced</span>}
                                                            </TableCell>
                                                            <TableCell className="whitespace-nowrap px-2 py-2 text-right font-medium tabular-nums">
                                                                {i.line_total != null ? (
                                                                    <>
                                                                        {formatCurrency(i.line_total)}
                                                                        {i.price_source === 'estimate' && (
                                                                            <span className="ml-1 text-[10px] font-normal text-muted-foreground">est.</span>
                                                                        )}
                                                                    </>
                                                                ) : '—'}
                                                            </TableCell>
                                                            <TableCell className="px-2 py-2">
                                                                {mineDraft && can('B5.6.edit') && (
                                                                    <button type="button" onClick={() => removeItem(i.id)}
                                                                        className="text-muted-foreground hover:text-red-600">
                                                                        <Trash2 className="h-3.5 w-3.5" />
                                                                    </button>
                                                                )}
                                                            </TableCell>
                                                        </TableRow>
                                                    ))}
                                                </TableBody>
                                            </Table>

                                            {rx.items.length > 0 && rx.status !== 'cancelled' && (
                                                <div className="mt-2 flex justify-end border-t pt-2 text-xs">
                                                    <span className="text-muted-foreground">
                                                        Rx total{rx.status === 'draft' ? ' (estimate)' : ''}:
                                                    </span>
                                                    <span className="ml-1 font-semibold tabular-nums">
                                                        {formatCurrency(rx.items.reduce((s, i) => s + (i.line_total ?? 0), 0))}
                                                    </span>
                                                </div>
                                            )}

                                            {/* C-2 override gate — reason per flagged item. */}
                                            {signing && (
                                                <div className="mt-3 space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3">
                                                    <p className="text-xs font-medium text-amber-800">
                                                        Safety flags need a reasoned override before signing (C-2):
                                                    </p>
                                                    {flaggedItems.map((i) => (
                                                        <div key={i.id} className="flex items-center gap-2">
                                                            <span className="w-48 shrink-0 truncate text-xs" title={i.interaction_note ?? i.contraindication_note ?? undefined}>
                                                                {i.drug}
                                                                {i.interaction_note && <span className="block text-[10px] text-red-700">{i.interaction_note}</span>}
                                                                {i.contraindication_note && <span className="block text-[10px] text-red-700">{i.contraindication_note}</span>}
                                                            </span>
                                                            <Input
                                                                value={signForm.data.overrides[i.id] ?? ''}
                                                                onChange={(e) => signForm.setData('overrides', {
                                                                    ...signForm.data.overrides, [i.id]: e.target.value,
                                                                })}
                                                                placeholder="Clinical justification…"
                                                            />
                                                        </div>
                                                    ))}
                                                    {signForm.errors.sign && <p className="text-xs text-red-600">{signForm.errors.sign}</p>}
                                                    <div className="flex gap-2">
                                                        <Button size="sm" onClick={() => signRx(rx.id)} disabled={signForm.processing}>
                                                            Sign with overrides
                                                        </Button>
                                                        <Button size="sm" variant="outline" onClick={() => setSignFor(null)}>Cancel</Button>
                                                    </div>
                                                </div>
                                            )}

                                            {cancelFor === rx.id && (
                                                <div className="mt-3 space-y-2 border-t pt-3">
                                                    <Input
                                                        value={cancelForm.data.reason}
                                                        onChange={(e) => cancelForm.setData('reason', e.target.value)}
                                                        placeholder="Cancel reason (optional)"
                                                    />
                                                    <div className="flex gap-2">
                                                        <Button size="sm" variant="destructive" onClick={() => cancelRx(rx.id)}
                                                            disabled={cancelForm.processing}>Confirm cancel</Button>
                                                        <Button size="sm" variant="outline" onClick={() => setCancelFor(null)}>Keep</Button>
                                                    </div>
                                                </div>
                                            )}
                                        </article>
                                    );
                                })}

                                {prescriptions.length === 0 && !composerOpen && (
                                    <p className="text-xs text-muted-foreground">No prescriptions yet.</p>
                                )}

                                {/* The dose composer — C-3 structured fields. */}
                                {encounterOpen && can('B5.6.create') && !composerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setComposerOpen(true)}>
                                        <Pill className="mr-1.5 h-3.5 w-3.5" /> Add medication
                                    </Button>
                                )}
                                {encounterOpen && can('B5.6.create') && composerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">Add item — same columns as the script</div>

                                        {/* The entry row — one line: medicine | dose | freq | days |
                                            qty | route, then instructions + indication below. */}
                                        <div className="grid grid-cols-12 items-start gap-2">
                                            <div className="col-span-12 xl:col-span-3">
                                                {drugSelected ? (
                                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                                        <Badge variant="secondary" className="gap-1">
                                                            {drugSelected.label ?? drugSelected.name}
                                                        </Badge>
                                                        {drugSelected.stock != null && (
                                                            <Badge variant={drugSelected.stock > 0 ? 'outline' : 'destructive'} className="text-[10px]">
                                                                {drugSelected.stock} in stock
                                                            </Badge>
                                                        )}
                                                        {drugSelected.price != null ? (
                                                            <Badge variant="outline" className="text-[10px]">{formatCurrency(drugSelected.price)}</Badge>
                                                        ) : drugSelected.id ? (
                                                            <Badge variant="warning" className="text-[10px]">no approved price</Badge>
                                                        ) : null}
                                                        {drugSelected.controlled && <Badge variant="destructive" className="text-[10px]">controlled</Badge>}
                                                        {/* A8.17 — soft flag, not a block. */}
                                                        {drugSelected.is_formulary === false && (
                                                            <Badge variant="warning" className="text-[10px]">non-formulary</Badge>
                                                        )}
                                                        <button type="button" onClick={clearDrug}
                                                            className="text-muted-foreground hover:text-foreground">
                                                            <X className="h-3.5 w-3.5" />
                                                        </button>
                                                    </div>
                                                ) : (
                                                    <div>
                                                        <Input
                                                            value={drugQuery}
                                                            onChange={(e) => setDrugQuery(e.target.value)}
                                                            placeholder="Medicine name…"
                                                        />
                                                        {drugOptions.length > 0 && (
                                                            <ul className="mt-1 max-h-40 overflow-y-auto rounded border bg-white">
                                                                {drugOptions.map((d) => {
                                                                    const conflicts = (d.allergens ?? []).filter((a) => allergenNames.includes(a));
                                                                    return (
                                                                        <li key={d.id}>
                                                                            <button type="button" onClick={() => pickDrug(d)}
                                                                                className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                                                {d.label}
                                                                                {d.stock != null && (
                                                                                    <span className={cn('ml-2 text-xs', d.stock > 0 ? 'text-muted-foreground' : 'font-medium text-red-600')}>
                                                                                        · {d.stock} in stock
                                                                                    </span>
                                                                                )}
                                                                                {d.price != null && (
                                                                                    <span className="ml-2 text-xs text-muted-foreground">
                                                                                        · {formatCurrency(d.price)}
                                                                                    </span>
                                                                                )}
                                                                                {d.controlled && <span className="ml-1 text-red-600">⊘</span>}
                                                                                {d.is_formulary === false && <span className="ml-1 text-xs text-amber-600">non-formulary</span>}
                                                                                {conflicts.length > 0 && (
                                                                                    <span className="ml-1 font-medium text-red-600">
                                                                                        ⚠ {conflicts.join(', ')} allergy
                                                                                    </span>
                                                                                )}
                                                                            </button>
                                                                        </li>
                                                                    );
                                                                })}
                                                            </ul>
                                                        )}
                                                        {drugQuery.trim().length >= 2 && !drugSearching && drugOptions.length === 0 && (
                                                            <button type="button" onClick={() => pickOtherDrug(drugQuery.trim())}
                                                                className="mt-1.5 text-xs text-teal-700 underline">
                                                                Add “{drugQuery.trim()}” as unlisted (unchecked)
                                                            </button>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                            <div className="col-span-6 flex gap-1 xl:col-span-2">
                                                <Input placeholder="Dose" value={itemForm.data.dose_amount}
                                                    onChange={(e) => itemForm.setData('dose_amount', e.target.value)} />
                                                <SearchableSelect value={itemForm.data.dose_unit} className="w-24"
                                                    onChange={(v) => itemForm.setData('dose_unit', v)}
                                                    options={prescriptionVocab?.dose_units ?? []} />
                                            </div>
                                            <div className="col-span-6 xl:col-span-1">
                                                <SearchableSelect value={itemForm.data.frequency_id}
                                                    placeholder="Freq"
                                                    onChange={(v) => itemForm.setData('frequency_id', v)}
                                                    options={prescriptionVocab?.frequencies ?? []} />
                                            </div>
                                            <div className="col-span-3 flex gap-1 xl:col-span-1">
                                                <Input placeholder="Days" value={itemForm.data.duration_days}
                                                    onChange={(e) => itemForm.setData('duration_days', e.target.value)} />
                                                {/* A8.11 — course-length presets; picking fills the
                                                    integer days (line snapshots the number). */}
                                                {(prescriptionVocab?.durations ?? []).length > 0 && (
                                                    <SearchableSelect value="" className="w-14" placeholder="…"
                                                        optionsClassName="w-40"
                                                        onChange={(v) => itemForm.setData('duration_days', String(v))}
                                                        options={(prescriptionVocab?.durations ?? []).map((d) => ({ value: d.days, label: d.label }))} />
                                                )}
                                            </div>
                                            <div className="col-span-3 xl:col-span-2">
                                                <div className="flex gap-1">
                                                    <Input placeholder="Qty" value={itemForm.data.quantity}
                                                        onChange={(e) => {
                                                            // Manual edit pauses the auto-fill until
                                                            // the field is cleared again.
                                                            setQtyManual(e.target.value !== '');
                                                            itemForm.setData('quantity', e.target.value);
                                                        }} />
                                                    <SearchableSelect value={itemForm.data.quantity_unit} className="w-24"
                                                        onChange={(v) => itemForm.setData('quantity_unit', v)}
                                                        options={prescriptionVocab?.quantity_units ?? []} />
                                                </div>
                                                {qtyFormula && (
                                                    <div className="mt-0.5 text-[10px] text-muted-foreground">
                                                        {qtyManual ? 'auto:' : '='} {qtyFormula.dose} × {qtyFormula.tpd}/day × {qtyFormula.days}d
                                                        {qtyManual ? ` = ${qtyFormula.qty}` : ''}
                                                    </div>
                                                )}
                                            </div>
                                            <div className="col-span-6 xl:col-span-3">
                                                <SearchableSelect value={itemForm.data.route_id}
                                                    placeholder="Route…"
                                                    optionsClassName="left-auto right-0 w-max min-w-full max-w-80"
                                                    onChange={(v) => itemForm.setData('route_id', v)}
                                                    options={prescriptionVocab?.routes ?? []} />
                                            </div>
                                        </div>

                                        {/* Pre-pick warnings — the C-2 heads-up before the hard stop. */}
                                        {drugSelected && (drugSelected.allergens ?? []).some((a) => allergenNames.includes(a)) && (
                                            <p className="rounded border border-red-300 bg-red-50 px-2 py-1.5 text-xs font-medium text-red-700">
                                                ALLERGY CONFLICT — patient is allergic to{' '}
                                                {drugSelected.allergens.filter((a) => allergenNames.includes(a)).join(', ')}.
                                                An override reason will be required at signing.
                                            </p>
                                        )}
                                        {drugSelected?.pregnancy_caution && patientPregnant && (
                                            <p className="rounded border border-amber-300 bg-amber-50 px-2 py-1.5 text-xs text-amber-800">
                                                Caution in pregnancy — this patient is pregnant. Override needed at signing.
                                            </p>
                                        )}
                                        {drugSelected?.is_formulary === false && !drugSelected.unchecked && (
                                            <p className="rounded border border-amber-300 bg-amber-50 px-2 py-1.5 text-xs text-amber-800">
                                                Non-formulary drug{drugSelected.generic ? ` (${drugSelected.generic})` : ''} —
                                                consider a formulary alternative if one is available.
                                            </p>
                                        )}
                                        {drugSelected?.unchecked && (
                                            <p className="rounded border px-2 py-1.5 text-xs text-muted-foreground">
                                                Unlisted drug — no formulary check possible; signing requires an override reason.
                                            </p>
                                        )}

                                        <div className="grid grid-cols-12 items-center gap-2">
                                            <div className="col-span-12 flex gap-1 xl:col-span-5">
                                                <Input placeholder="Instructions — e.g. after food, at night (optional)"
                                                    value={itemForm.data.sig}
                                                    onChange={(e) => itemForm.setData('sig', e.target.value)} />
                                                {/* A8.10 — preset sig texts; picking fills the
                                                    free-text field (line snapshots the string). */}
                                                {(prescriptionVocab?.sig_templates ?? []).length > 0 && (
                                                    <SearchableSelect value="" className="w-32" placeholder="Preset…"
                                                        optionsClassName="left-auto right-0 w-64"
                                                        onChange={(v) => itemForm.setData('sig', v)}
                                                        options={(prescriptionVocab?.sig_templates ?? []).map((s) => ({ value: s.text, label: s.label }))} />
                                                )}
                                            </div>
                                            <div className="col-span-12 xl:col-span-3">
                                                <SearchableSelect value={itemForm.data.diagnosis_id}
                                                    placeholder="Indication (dx)…"
                                                    optionsClassName="left-auto right-0 w-max min-w-full max-w-96"
                                                    onChange={(v) => itemForm.setData('diagnosis_id', v)}
                                                    options={activeDx.map((d) => ({ value: d.id, label: d.label }))} />
                                            </div>
                                            <div className="col-span-12 flex items-center justify-end gap-3 xl:col-span-4">
                                                {/* A8.24 line preview — what this item posts to the
                                                    meds bill at signing (patient's category price). */}
                                                {drugSelected?.id && (
                                                    drugSelected.price == null ? (
                                                        <span className="text-xs text-amber-700">bills 0.00 — unpriced</span>
                                                    ) : (
                                                        <span className="text-sm">
                                                            <span className="text-muted-foreground">
                                                                {formatCurrency(drugSelected.price)} × {parseFloat(itemForm.data.quantity) || 0}
                                                            </span>
                                                            {' = '}
                                                            <span className="font-semibold tabular-nums">
                                                                {formatCurrency(drugSelected.price * (parseFloat(itemForm.data.quantity) || 0))}
                                                            </span>
                                                        </span>
                                                    )
                                                )}
                                                <Button size="sm" onClick={addItem} disabled={itemForm.processing}>Add item</Button>
                                                <Button size="sm" variant="outline"
                                                    onClick={() => { setComposerOpen(false); clearDrug(); setQtyManual(false); itemForm.reset(); itemForm.clearErrors(); }}>
                                                    Done
                                                </Button>
                                            </div>
                                        </div>

                                        {Object.values(itemForm.errors)[0] && (
                                            <p className="text-xs text-red-600">{Object.values(itemForm.errors)[0]}</p>
                                        )}
                                    </div>
                                )}
                                {!encounterOpen && prescriptions.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}

                                {rxGrandTotal > 0 && (
                                    <div className="flex items-center justify-end gap-6 rounded-md border bg-muted/40 px-4 py-2.5">
                                        <span className="text-sm text-muted-foreground">
                                            Total across prescriptions — estimate until signed; the
                                            bill posts at signing and the pharmacy gate holds until it settles.
                                        </span>
                                        <span className="text-base font-semibold tabular-nums">{formatCurrency(rxGrandTotal)}</span>
                                    </div>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.7 — lab requisitions: the order goes to the
                        bench named on each test; per-line status is the
                        B6 pipeline's read model. */}
                    <Section title="Laboratory" icon={Microscope} count={labOrders.length || null}>
                        {!can('B5.7.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view lab orders.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {labOrders.map((o) => {
                                    const allPending = o.items.every((i) => ['ordered', 'cancelled'].includes(i.status));
                                    return (
                                        <article key={o.id}
                                            className={cn('rounded-md border p-4',
                                                o.status === 'cancelled' ? 'border-dashed opacity-75' : 'border-blue-200 bg-blue-50/30')}>
                                            <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge variant={o.status === 'cancelled' ? 'destructive' : 'info'} className="text-[10px]">
                                                        {o.status}
                                                    </Badge>
                                                    <Badge variant={o.priority === 'stat' ? 'destructive' : o.priority === 'urgent' ? 'warning' : 'secondary'}
                                                        className="text-[10px]">{o.priority}</Badge>
                                                    {o.bill && !['paid', 'cancelled'].includes(o.bill.status) && (
                                                        <Badge variant="warning" className="text-[10px]">
                                                            {o.bill.status === 'part_paid' ? 'part paid' : 'unpaid'} — cashier first
                                                        </Badge>
                                                    )}
                                                    <span className="text-xs font-medium">Order #{o.id}</span>
                                                    <span className="text-[10px] text-muted-foreground">
                                                        {o.ordered_by} · {formatDateTime(o.ordered_at)}
                                                    </span>
                                                </div>
                                                {o.status === 'ordered' && allPending && encounterOpen && can('B5.7.edit')
                                                    && cancelFor !== `order-${o.id}` && (
                                                    <Button size="sm" variant="ghost" className="text-red-600"
                                                        onClick={() => setCancelFor(`order-${o.id}`)}>Cancel order</Button>
                                                )}
                                            </header>

                                            {o.clinical_note && (
                                                <p className="mb-2 text-xs italic text-muted-foreground">“{o.clinical_note}”</p>
                                            )}
                                            {o.status === 'cancelled' && (
                                                <p className="mb-2 text-[10px] text-red-700">
                                                    Cancelled by {o.cancelled_by}{o.cancelled_reason ? ` — ${o.cancelled_reason}` : ''}
                                                </p>
                                            )}

                                            <div className="space-y-1.5">
                                                {o.items.map((i) => (
                                                    <div key={i.id}
                                                        className={cn('flex items-center justify-between gap-2 rounded border bg-white px-2.5 py-1.5 text-sm',
                                                            i.status === 'cancelled' && 'opacity-60')}>
                                                        <div className="min-w-0">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className={cn('font-medium', i.status === 'cancelled' && 'line-through')}>{i.test}</span>
                                                                <span className="font-mono text-[10px] text-muted-foreground">{i.code}</span>
                                                                {i.restricted && <Lock className="h-3 w-3 text-muted-foreground" />}
                                                                <Badge variant={i.status === 'ordered' ? 'warning' : i.status === 'cancelled' ? 'destructive' : 'success'}
                                                                    className="text-[10px]">{i.status}</Badge>
                                                                {i.price != null && (
                                                                    <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(i.price)}</Badge>
                                                                )}
                                                                {i.fasting && <Badge variant="outline" className="text-[10px]">fasting</Badge>}
                                                                {i.consent_obtained && <Badge variant="outline" className="text-[10px] text-emerald-700">consent ✓</Badge>}
                                                            </div>
                                                            <div className="text-[10px] text-muted-foreground">
                                                                {[i.section, i.specimen, i.indication && `for ${i.indication}`].filter(Boolean).join(' · ')}
                                                                {i.price == null && !i.restricted && i.status !== 'cancelled' && (
                                                                    <span className="font-medium text-amber-700"> · unpriced</span>
                                                                )}
                                                            </div>
                                                            {i.cancelled_reason && (
                                                                <div className="text-[10px] text-red-700">withdrawn: {i.cancelled_reason}</div>
                                                            )}
                                                            {i.result && (
                                                                <div className="mt-1.5 space-y-1 rounded border border-teal-100 bg-teal-50/50 p-2">
                                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10px] text-muted-foreground">
                                                                        <span className="font-medium text-teal-800">Result — v{i.result.version}</span>
                                                                        <span>validated by {i.result.validated_by}</span>
                                                                        <span>released {i.result.released_at} by {i.result.released_by}</span>
                                                                        {can('B6.7.view') && (
                                                                            <Button size="sm" variant="ghost" className="ml-auto h-6 px-2 text-[10px]" asChild>
                                                                                <a href={url(`laboratory/results/${i.result.id}/print`)} target="_blank" rel="noreferrer">
                                                                                    <Printer className="h-3 w-3" /> Report
                                                                                </a>
                                                                            </Button>
                                                                        )}
                                                                    </div>
                                                                    <div className="flex flex-wrap gap-1">
                                                                        {i.result.values.map((v, k) => (
                                                                            <LabResultBadge key={k} flag={v.flag} value={v.value} unit={v.unit} />
                                                                        ))}
                                                                    </div>
                                                                </div>
                                                            )}
                                                        </div>
                                                        {o.status === 'ordered' && i.status === 'ordered' && encounterOpen && can('B5.7.edit') && (
                                                            <button type="button" onClick={() => setCancelFor(`item-${i.id}`)}
                                                                className="shrink-0 text-muted-foreground hover:text-red-600">
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </button>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>

                                            {o.status !== 'cancelled' && o.items.some((i) => i.status !== 'cancelled') && (
                                                <div className="mt-2 flex justify-end border-t pt-2 text-xs">
                                                    <span className="text-muted-foreground">Order total:</span>
                                                    <span className="ml-1 font-semibold tabular-nums">
                                                        {formatCurrency(o.items.reduce((s, i) => s + (i.status === 'cancelled' ? 0 : (i.price ?? 0)), 0))}
                                                    </span>
                                                </div>
                                            )}

                                            {cancelFor === `order-${o.id}` && (
                                                <CancelBox form={labCancelForm} onConfirm={() => cancelLabOrder(o.id)} onClose={() => setCancelFor(null)} />
                                            )}
                                            {o.items.some((i) => cancelFor === `item-${i.id}`) && (
                                                <CancelBox form={labCancelForm}
                                                    onConfirm={() => cancelLabItem(Number(cancelFor.slice(5)))}
                                                    onClose={() => setCancelFor(null)} />
                                            )}
                                        </article>
                                    );
                                })}

                                {labOrders.length === 0 && !labComposerOpen && (
                                    <p className="text-xs text-muted-foreground">No lab orders yet.</p>
                                )}

                                {/* The order composer — multi-test pick + priority + note. */}
                                {encounterOpen && can('B5.7.create') && !labComposerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setLabComposerOpen(true)}>
                                        <Microscope className="mr-1.5 h-3.5 w-3.5" /> Order tests
                                    </Button>
                                )}
                                {encounterOpen && can('B5.7.create') && labComposerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">New requisition</div>
                                        <div>
                                            <Input
                                                value={labQuery}
                                                onChange={(e) => setLabQuery(e.target.value)}
                                                placeholder="Search the test catalogue…"
                                            />
                                            {labOptions.length > 0 && (
                                                <ul className="mt-1 max-h-40 overflow-y-auto rounded border bg-white">
                                                    {labOptions.map((t) => (
                                                        <li key={t.id}>
                                                            <button type="button" onClick={() => pickTest(t)}
                                                                className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                                {t.name}
                                                                <span className="ml-1 font-mono text-[10px] text-muted-foreground">{t.code}</span>
                                                                {t.is_panel
                                                                    ? <span className="ml-1 rounded bg-primary/10 px-1 text-[10px] text-primary">panel · {t.components} tests</span>
                                                                    : null}
                                                                <span className="ml-1 text-[10px] text-muted-foreground">
                                                                    {t.section}{t.specimen ? ` · ${t.specimen}` : ''}{t.fasting ? ' · fasting' : ''}
                                                                </span>
                                                                {t.price != null
                                                                    ? <span className="ml-2 text-xs text-muted-foreground">· {formatCurrency(t.price)}</span>
                                                                    : <span className="ml-2 text-[10px] text-amber-700">· unpriced</span>}
                                                            </button>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>

                                        {pickedTests.length > 0 && (
                                            <div className="space-y-1">
                                                {pickedTests.map((t) => (
                                                    <div key={t.id} className="rounded border bg-white px-2.5 py-1.5">
                                                        <div className="flex items-center gap-2">
                                                            <Badge variant="secondary" className="gap-1 text-xs">
                                                                {t.name}
                                                                {t.restricted && <Lock className="h-3 w-3" />}
                                                                {t.is_panel && <span className="text-[9px] text-primary">· {t.components} tests</span>}
                                                            </Badge>
                                                            {t.price != null
                                                                ? <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(t.price)}</Badge>
                                                                : <Badge variant="warning" className="text-[10px]">no price</Badge>}
                                                            <SearchableSelect className="h-7 flex-1 text-xs" value={t.diagnosis_id}
                                                                placeholder="indication (dx)…"
                                                                onChange={(v) => testDx(t.id, v)}
                                                                options={activeDx.map((d) => ({ value: d.id, label: d.label }))} />
                                                            <button type="button" onClick={() => dropTest(t.id)}
                                                                className="text-muted-foreground hover:text-foreground">
                                                                <X className="h-3.5 w-3.5" />
                                                            </button>
                                                        </div>
                                                        {t.consent_required && (
                                                            <div className="mt-1.5 flex items-center gap-2">
                                                                <label className={cn('flex items-center gap-1.5 text-xs font-medium',
                                                                    t.consent_obtained ? 'text-emerald-700' : 'text-amber-700')}>
                                                                    <Checkbox checked={!!t.consent_obtained}
                                                                        onChange={(e) => testConsent(t.id, { consent_obtained: e.target.checked })} />
                                                                    Patient consent recorded (C-11)
                                                                </label>
                                                                <Input
                                                                    placeholder="consent note (optional)"
                                                                    value={t.consent_note}
                                                                    onChange={(e) => testConsent(t.id, { consent_note: e.target.value })}
                                                                    className="h-7 flex-1 text-xs"
                                                                />
                                                            </div>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        )}

                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            <SearchableSelect value={labForm.data.priority}
                                                onChange={(v) => labForm.setData('priority', v)}
                                                options={[['routine', 'routine'], ['urgent', 'urgent'], ['stat', 'STAT']]} />
                                            <div className="sm:col-span-2">
                                                <Input placeholder="Clinical note for the lab (optional)"
                                                    value={labForm.data.clinical_note}
                                                    onChange={(e) => labForm.setData('clinical_note', e.target.value)} />
                                            </div>
                                        </div>

                                        {(labForm.errors.tests || labForm.errors.priority) && (
                                            <p className="text-xs text-red-600">{labForm.errors.tests ?? labForm.errors.priority}</p>
                                        )}
                                        {consentMissing && (
                                            <p className="text-xs text-amber-700">
                                                A consent-required test is in the order — record the patient's consent flag first (C-11).
                                            </p>
                                        )}
                                        <div className="flex items-center gap-2">
                                            <Button size="sm" onClick={submitOrder}
                                                disabled={labForm.processing || pickedTests.length === 0 || consentMissing}>
                                                Send order ({pickedTests.length})
                                            </Button>
                                            <Button size="sm" variant="outline"
                                                onClick={() => { setLabComposerOpen(false); setPickedTests([]); labForm.reset(); labForm.clearErrors(); }}>
                                                Cancel
                                            </Button>
                                            {pickedTests.length > 0 && (
                                                <span className="ml-auto text-xs text-muted-foreground">
                                                    Order total:
                                                    <span className="ml-1 font-semibold tabular-nums text-foreground">
                                                        {formatCurrency(pickedTests.reduce((s, t) => s + (t.price ?? 0), 0))}
                                                    </span>
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                )}
                                {!encounterOpen && labOrders.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}

                                {labGrandTotal > 0 && (
                                    <div className="flex items-center justify-end gap-6 rounded-md border bg-muted/40 px-4 py-2.5">
                                        <span className="text-sm text-muted-foreground">
                                            Total across lab orders — the catalogue list price per test.
                                        </span>
                                        <span className="text-base font-semibold tabular-nums">{formatCurrency(labGrandTotal)}</span>
                                    </div>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.8 — imaging requisitions: the order goes to
                        the modality named on each study; per-line status
                        is the B7 pipeline's read model. Contrast /
                        pregnancy flags surface for the radiographer. */}
                    <Section title="Imaging" icon={ScanLine} count={imagingOrders.length || null}>
                        {!can('B5.8.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view imaging orders.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {imagingOrders.map((o) => {
                                    const allPending = o.items.every((i) => ['ordered', 'cancelled'].includes(i.status));
                                    return (
                                        <article key={o.id}
                                            className={cn('rounded-md border p-4',
                                                o.status === 'cancelled' ? 'border-dashed opacity-75' : 'border-indigo-200 bg-indigo-50/30')}>
                                            <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge variant={o.status === 'cancelled' ? 'destructive' : 'info'} className="text-[10px]">
                                                        {o.status}
                                                    </Badge>
                                                    <Badge variant={o.priority === 'stat' ? 'destructive' : o.priority === 'urgent' ? 'warning' : 'secondary'}
                                                        className="text-[10px]">{o.priority}</Badge>
                                                    {o.bill && !['paid', 'cancelled'].includes(o.bill.status) && (
                                                        <Badge variant="warning" className="text-[10px]">
                                                            {o.bill.status === 'part_paid' ? 'part paid' : 'unpaid'} — cashier first
                                                        </Badge>
                                                    )}
                                                    <span className="text-xs font-medium">Order #{o.id}</span>
                                                    <span className="text-[10px] text-muted-foreground">
                                                        {o.ordered_by} · {formatDateTime(o.ordered_at)}
                                                    </span>
                                                </div>
                                                {o.status === 'ordered' && allPending && encounterOpen && can('B5.8.edit')
                                                    && cancelFor !== `imgorder-${o.id}` && (
                                                    <Button size="sm" variant="ghost" className="text-red-600"
                                                        onClick={() => setCancelFor(`imgorder-${o.id}`)}>Cancel order</Button>
                                                )}
                                            </header>

                                            {o.clinical_note && (
                                                <p className="mb-2 text-xs italic text-muted-foreground">“{o.clinical_note}”</p>
                                            )}
                                            {o.status === 'cancelled' && (
                                                <p className="mb-2 text-[10px] text-red-700">
                                                    Cancelled by {o.cancelled_by}{o.cancelled_reason ? ` — ${o.cancelled_reason}` : ''}
                                                </p>
                                            )}

                                            <div className="space-y-1.5">
                                                {o.items.map((i) => (
                                                    <div key={i.id}
                                                        className={cn('flex items-center justify-between gap-2 rounded border bg-white px-2.5 py-1.5 text-sm',
                                                            i.status === 'cancelled' && 'opacity-60')}>
                                                        <div className="min-w-0">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className={cn('font-medium', i.status === 'cancelled' && 'line-through')}>{i.test}</span>
                                                                <span className="font-mono text-[10px] text-muted-foreground">{i.code}</span>
                                                                {i.side && <Badge variant="secondary" className="text-[10px]">{i.side}</Badge>}
                                                                <Badge variant={i.status === 'ordered' ? 'warning' : i.status === 'cancelled' ? 'destructive' : 'success'}
                                                                    className="text-[10px]">{i.status}</Badge>
                                                                {i.price != null && (
                                                                    <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(i.price)}</Badge>
                                                                )}
                                                                {i.contrast_flag && (
                                                                    <Badge variant="destructive" className="text-[10px]">⚠ contrast allergy</Badge>
                                                                )}
                                                                {i.pregnancy_flag && (
                                                                    <Badge variant="destructive" className="text-[10px]">⚠ pregnancy</Badge>
                                                                )}
                                                                {i.uses_contrast && !i.contrast_flag && (
                                                                    <Badge variant="outline" className="text-[10px]">contrast</Badge>
                                                                )}
                                                            </div>
                                                            <div className="text-[10px] text-muted-foreground">
                                                                {[i.modality, i.region, i.indication && `for ${i.indication}`].filter(Boolean).join(' · ')}
                                                                {i.price == null && i.status !== 'cancelled' && (
                                                                    <span className="font-medium text-amber-700"> · unpriced</span>
                                                                )}
                                                            </div>
                                                            {i.cancelled_reason && (
                                                                <div className="text-[10px] text-red-700">withdrawn: {i.cancelled_reason}</div>
                                                            )}
                                                            {i.report && (
                                                                <div className="mt-1.5 space-y-1 rounded border border-teal-100 bg-teal-50/50 p-2">
                                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10px] text-muted-foreground">
                                                                        <span className="font-medium text-teal-800">Report — v{i.report.version}</span>
                                                                        <span>by {i.report.reported_by}</span>
                                                                        <span>approved {i.report.approved_at} by {i.report.approved_by}</span>
                                                                        {can('B7.5.view') && (
                                                                            <Button size="sm" variant="ghost" className="ml-auto h-6 px-2 text-[10px]" asChild>
                                                                                <a href={url(`radiology/reports/${i.report.id}/print`)} target="_blank" rel="noreferrer">
                                                                                    <Printer className="h-3 w-3" /> Report
                                                                                </a>
                                                                            </Button>
                                                                        )}
                                                                    </div>
                                                                    {i.report.technique && (
                                                                        <p className="text-[11px]"><span className="font-medium text-muted-foreground">Technique:</span> {i.report.technique}</p>
                                                                    )}
                                                                    {i.report.findings && (
                                                                        <p className="whitespace-pre-wrap text-[11px]"><span className="font-medium text-muted-foreground">Findings:</span> {i.report.findings}</p>
                                                                    )}
                                                                    {i.report.impression && (
                                                                        <p className="whitespace-pre-wrap text-[11px] font-medium"><span className="text-muted-foreground">Impression:</span> {i.report.impression}</p>
                                                                    )}
                                                                    {/* B7.4↔chart — the attached images the radiographer
                                                                        filed open inline via the scoped download route. */}
                                                                    {i.report.images?.length > 0 && (
                                                                        <div className="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px]">
                                                                            <span className="font-medium text-muted-foreground">Images:</span>
                                                                            {i.report.images.map((im) => (
                                                                                <a key={im.id} href={url(`radiology/images/${im.id}`)} target="_blank" rel="noreferrer"
                                                                                    className="inline-flex items-center gap-1 text-teal-700 hover:underline">
                                                                                    <ImageIcon className="h-3 w-3" /> {im.name}
                                                                                </a>
                                                                            ))}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            )}
                                                            {i.pacs_url && (
                                                                <a href={i.pacs_url} target="_blank" rel="noreferrer"
                                                                    className="mt-1 inline-flex items-center gap-1 text-[11px] text-teal-700 hover:underline">
                                                                    <ExternalLink className="h-3 w-3" /> Open study in the PACS viewer
                                                                </a>
                                                            )}
                                                        </div>
                                                        {o.status === 'ordered' && i.status === 'ordered' && encounterOpen && can('B5.8.edit') && (
                                                            <button type="button" onClick={() => setCancelFor(`imgitem-${i.id}`)}
                                                                className="shrink-0 text-muted-foreground hover:text-red-600">
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </button>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>

                                            {o.status !== 'cancelled' && o.items.some((i) => i.status !== 'cancelled') && (
                                                <div className="mt-2 flex justify-end border-t pt-2 text-xs">
                                                    <span className="text-muted-foreground">Order total:</span>
                                                    <span className="ml-1 font-semibold tabular-nums">
                                                        {formatCurrency(o.items.reduce((s, i) => s + (i.status === 'cancelled' ? 0 : (i.price ?? 0)), 0))}
                                                    </span>
                                                </div>
                                            )}

                                            {cancelFor === `imgorder-${o.id}` && (
                                                <CancelBox form={imgCancelForm} onConfirm={() => cancelImgOrder(o.id)} onClose={() => setCancelFor(null)} />
                                            )}
                                            {o.items.some((i) => cancelFor === `imgitem-${i.id}`) && (
                                                <CancelBox form={imgCancelForm}
                                                    onConfirm={() => cancelImgItem(Number(cancelFor.slice(8)))}
                                                    onClose={() => setCancelFor(null)} />
                                            )}
                                        </article>
                                    );
                                })}

                                {imagingOrders.length === 0 && !imgComposerOpen && (
                                    <p className="text-xs text-muted-foreground">No imaging orders yet.</p>
                                )}

                                {/* The order composer — multi-study pick + side + priority + note. */}
                                {encounterOpen && can('B5.8.create') && !imgComposerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setImgComposerOpen(true)}>
                                        <ScanLine className="mr-1.5 h-3.5 w-3.5" /> Order imaging
                                    </Button>
                                )}
                                {encounterOpen && can('B5.8.create') && imgComposerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">New imaging requisition</div>
                                        <div>
                                            <Input
                                                value={imgQuery}
                                                onChange={(e) => setImgQuery(e.target.value)}
                                                placeholder="Search the imaging catalogue…"
                                            />
                                            {imgOptions.length > 0 && (
                                                <ul className="mt-1 max-h-40 overflow-y-auto rounded border bg-white">
                                                    {imgOptions.map((t) => (
                                                        <li key={t.id}>
                                                            <button type="button" onClick={() => pickStudy(t)}
                                                                className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                                {t.name}
                                                                <span className="ml-1 font-mono text-[10px] text-muted-foreground">{t.code}</span>
                                                                <span className="ml-1 text-[10px] text-muted-foreground">
                                                                    {t.modality}{t.region ? ` · ${t.region}` : ''}
                                                                    {t.duration ? ` · ${t.duration} min` : ''}
                                                                    {t.uses_contrast ? ' · contrast' : ''}
                                                                </span>
                                                                {t.price != null
                                                                    ? <span className="ml-2 text-xs text-muted-foreground">· {formatCurrency(t.price)}</span>
                                                                    : <span className="ml-2 text-[10px] text-amber-700">· unpriced</span>}
                                                            </button>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>

                                        {pickedStudies.length > 0 && (
                                            <div className="space-y-1">
                                                {pickedStudies.map((t) => (
                                                    <div key={t.id} className="flex items-center gap-2 rounded border bg-white px-2.5 py-1.5">
                                                        <Badge variant="secondary" className="gap-1 text-xs">{t.name}</Badge>
                                                        {t.price != null
                                                            ? <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(t.price)}</Badge>
                                                            : <Badge variant="warning" className="text-[10px]">no price</Badge>}
                                                        <SearchableSelect className="h-7 w-24 text-xs" value={t.side}
                                                            placeholder="side…"
                                                            onChange={(v) => studyField(t.id, 'side', v)}
                                                            options={['left', 'right', 'bilateral']} />
                                                        <SearchableSelect className="h-7 flex-1 text-xs" value={t.diagnosis_id}
                                                            placeholder="indication (dx)…"
                                                            onChange={(v) => studyField(t.id, 'diagnosis_id', v)}
                                                            options={activeDx.map((d) => ({ value: d.id, label: d.label }))} />
                                                        <button type="button" onClick={() => dropStudy(t.id)}
                                                            className="text-muted-foreground hover:text-foreground">
                                                            <X className="h-3.5 w-3.5" />
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>
                                        )}

                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            <SearchableSelect value={imgForm.data.priority}
                                                onChange={(v) => imgForm.setData('priority', v)}
                                                options={[['routine', 'routine'], ['urgent', 'urgent'], ['stat', 'STAT']]} />
                                            <div className="sm:col-span-2">
                                                <Input placeholder="Clinical note for the radiologist (optional)"
                                                    value={imgForm.data.clinical_note}
                                                    onChange={(e) => imgForm.setData('clinical_note', e.target.value)} />
                                            </div>
                                        </div>

                                        {(imgForm.errors.tests || imgForm.errors.priority) && (
                                            <p className="text-xs text-red-600">{imgForm.errors.tests ?? imgForm.errors.priority}</p>
                                        )}
                                        <div className="flex items-center gap-2">
                                            <Button size="sm" onClick={submitImaging}
                                                disabled={imgForm.processing || pickedStudies.length === 0}>
                                                Send order ({pickedStudies.length})
                                            </Button>
                                            <Button size="sm" variant="outline"
                                                onClick={() => { setImgComposerOpen(false); setPickedStudies([]); imgForm.reset(); imgForm.clearErrors(); }}>
                                                Cancel
                                            </Button>
                                            {pickedStudies.length > 0 && (
                                                <span className="ml-auto text-xs text-muted-foreground">
                                                    Order total:
                                                    <span className="ml-1 font-semibold tabular-nums text-foreground">
                                                        {formatCurrency(pickedStudies.reduce((s, t) => s + (t.price ?? 0), 0))}
                                                    </span>
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                )}
                                {!encounterOpen && imagingOrders.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}

                                {imgGrandTotal > 0 && (
                                    <div className="flex items-center justify-end gap-6 rounded-md border bg-muted/40 px-4 py-2.5">
                                        <span className="text-sm text-muted-foreground">
                                            Total across imaging orders — the catalogue list price per study.
                                        </span>
                                        <span className="text-base font-semibold tabular-nums">{formatCurrency(imgGrandTotal)}</span>
                                    </div>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.9 — procedure requisitions: site + anesthesia
                        per line, the consent flag surfacing for the
                        room before it proceeds. */}
                    <Section title="Procedures" icon={Scissors} count={procedureOrders.length || null}>
                        {!can('B5.9.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view procedure orders.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {procedureOrders.map((o) => {
                                    const allPending = o.items.every((i) => ['ordered', 'cancelled'].includes(i.status));
                                    return (
                                        <article key={o.id}
                                            className={cn('rounded-md border p-4',
                                                o.status === 'cancelled' ? 'border-dashed opacity-75' : 'border-amber-200 bg-amber-50/30')}>
                                            <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge variant={o.status === 'cancelled' ? 'destructive' : 'info'} className="text-[10px]">
                                                        {o.status}
                                                    </Badge>
                                                    <Badge variant={o.priority === 'stat' ? 'destructive' : o.priority === 'urgent' ? 'warning' : 'secondary'}
                                                        className="text-[10px]">{o.priority}</Badge>
                                                    {o.bill && !['paid', 'cancelled'].includes(o.bill.status) && (
                                                        <Badge variant="warning" className="text-[10px]">
                                                            {o.bill.status === 'part_paid' ? 'part paid' : 'unpaid'} — cashier first
                                                        </Badge>
                                                    )}
                                                    <span className="text-xs font-medium">Order #{o.id}</span>
                                                    <span className="text-[10px] text-muted-foreground">
                                                        {o.ordered_by} · {formatDateTime(o.ordered_at)}
                                                    </span>
                                                    {o.requested_for && (
                                                        <Badge variant="outline" className="text-[10px]">for {formatDate(o.requested_for)}</Badge>
                                                    )}
                                                </div>
                                                {o.status === 'ordered' && allPending && encounterOpen && can('B5.9.edit')
                                                    && cancelFor !== `procorder-${o.id}` && (
                                                    <Button size="sm" variant="ghost" className="text-red-600"
                                                        onClick={() => setCancelFor(`procorder-${o.id}`)}>Cancel order</Button>
                                                )}
                                            </header>

                                            {o.clinical_note && (
                                                <p className="mb-2 text-xs italic text-muted-foreground">“{o.clinical_note}”</p>
                                            )}
                                            {o.status === 'cancelled' && (
                                                <p className="mb-2 text-[10px] text-red-700">
                                                    Cancelled by {o.cancelled_by}{o.cancelled_reason ? ` — ${o.cancelled_reason}` : ''}
                                                </p>
                                            )}

                                            <div className="space-y-1.5">
                                                {o.items.map((i) => (
                                                    <div key={i.id}
                                                        className={cn('flex items-center justify-between gap-2 rounded border bg-white px-2.5 py-1.5 text-sm',
                                                            i.status === 'cancelled' && 'opacity-60')}>
                                                        <div className="min-w-0">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className={cn('font-medium', i.status === 'cancelled' && 'line-through')}>{i.procedure}</span>
                                                                <span className="font-mono text-[10px] text-muted-foreground">{i.code}</span>
                                                                <Badge variant={{ ordered: 'warning', scheduled: 'warning', in_progress: 'info', done: 'success', cancelled: 'destructive' }[i.status] ?? 'outline'}
                                                                    className="text-[10px]">{i.status}</Badge>
                                                                {i.price != null && (
                                                                    <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(i.price)}</Badge>
                                                                )}
                                                                {i.consent && !i.consent_obtained && (
                                                                    <Badge variant="destructive" className="text-[10px]">consent required</Badge>
                                                                )}
                                                                {i.consent && i.consent_obtained && (
                                                                    <Badge variant="success" className="text-[10px]">
                                                                        consent ✓{i.consent_docs > 0 ? ` (+${i.consent_docs}📎)` : ''}
                                                                    </Badge>
                                                                )}
                                                                {i.theatre && (
                                                                    <Badge variant="outline" className="text-[10px]">theatre</Badge>
                                                                )}
                                                            </div>
                                                            <div className="text-[10px] text-muted-foreground">
                                                                {[i.site && `site: ${i.site}`, i.anesthesia && `${i.anesthesia} anaesthesia`,
                                                                    i.indication && `for ${i.indication}`].filter(Boolean).join(' · ')}
                                                                {i.price == null && i.status !== 'cancelled' && (
                                                                    <span className="font-medium text-amber-700"> · unpriced</span>
                                                                )}
                                                            </div>
                                                            {i.cancelled_reason && (
                                                                <div className="text-[10px] text-red-700">withdrawn: {i.cancelled_reason}</div>
                                                            )}
                                                            {(i.scheduled_for || i.started_at || i.performed_at) && (
                                                                <div className="text-[10px] text-muted-foreground">
                                                                    {[
                                                                        i.scheduled_for && `booked ${i.scheduled_for}${i.room ? ` · ${i.room}` : ''}`,
                                                                        i.started_at && `in room ${i.started_at}${i.started_by ? ` · ${i.started_by}` : ''}`,
                                                                        i.performed_at && `done ${i.performed_at}${i.performed_by ? ` · ${i.performed_by}` : ''}`,
                                                                    ].filter(Boolean).join(' · ')}
                                                                </div>
                                                            )}
                                                            {i.perform_note && ['done', 'documented', 'approved'].includes(i.status) && (
                                                                <div className="text-[10px] italic text-muted-foreground">“{i.perform_note}”</div>
                                                            )}
                                                            {/* B4.8↔chart — the approved operative documents
                                                                (op note + anaesthesia chart) read back like the
                                                                imaging report; pipeline position rides the badge. */}
                                                            {(i.records ?? []).map((r) => (
                                                                <div key={r.id} className="mt-1.5 space-y-1 rounded border border-teal-100 bg-teal-50/50 p-2">
                                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10px] text-muted-foreground">
                                                                        <span className="font-medium text-teal-800">
                                                                            {r.doc_type === 'anaesthesia' ? 'Anaesthesia record' : 'Operative note'} — v{r.version}
                                                                        </span>
                                                                        <span>by {r.reported_by}</span>
                                                                        <span>approved {r.approved_at} by {r.approved_by}</span>
                                                                        {can('B4.9.view') && (
                                                                            <Button size="sm" variant="ghost" className="ml-auto h-6 px-2 text-[10px]" asChild>
                                                                                <a href={url(`procedure-room/records/${r.id}/print`)} target="_blank" rel="noreferrer">
                                                                                    <Printer className="h-3 w-3" /> Print
                                                                                </a>
                                                                            </Button>
                                                                        )}
                                                                    </div>
                                                                    {r.technique && (
                                                                        <p className="text-[11px]"><span className="font-medium text-muted-foreground">Technique:</span> {r.technique}</p>
                                                                    )}
                                                                    {r.findings && (
                                                                        <p className="whitespace-pre-wrap text-[11px]"><span className="font-medium text-muted-foreground">Findings:</span> {r.findings}</p>
                                                                    )}
                                                                    {r.outcome && (
                                                                        <p className="whitespace-pre-wrap text-[11px] font-medium"><span className="text-muted-foreground">Outcome:</span> {r.outcome}</p>
                                                                    )}
                                                                    {r.complications && (
                                                                        <p className="text-[11px]"><span className="font-medium text-muted-foreground">Complications:</span> {r.complications}</p>
                                                                    )}
                                                                </div>
                                                            ))}
                                                        </div>
                                                        {o.status === 'ordered' && i.status === 'ordered' && encounterOpen && can('B5.9.edit') && (
                                                            <button type="button" onClick={() => setCancelFor(`procitem-${i.id}`)}
                                                                className="shrink-0 text-muted-foreground hover:text-red-600">
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </button>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>

                                            {o.status !== 'cancelled' && o.items.some((i) => i.status !== 'cancelled') && (
                                                <div className="mt-2 flex justify-end border-t pt-2 text-xs">
                                                    <span className="text-muted-foreground">Order total:</span>
                                                    <span className="ml-1 font-semibold tabular-nums">
                                                        {formatCurrency(o.items.reduce((s, i) => s + (i.status === 'cancelled' ? 0 : (i.price ?? 0)), 0))}
                                                    </span>
                                                </div>
                                            )}

                                            {cancelFor === `procorder-${o.id}` && (
                                                <CancelBox form={procCancelForm} onConfirm={() => cancelProcOrder(o.id)} onClose={() => setCancelFor(null)} />
                                            )}
                                            {o.items.some((i) => cancelFor === `procitem-${i.id}`) && (
                                                <CancelBox form={procCancelForm}
                                                    onConfirm={() => cancelProcItem(Number(cancelFor.slice(9)))}
                                                    onClose={() => setCancelFor(null)} />
                                            )}
                                        </article>
                                    );
                                })}

                                {procedureOrders.length === 0 && !procComposerOpen && (
                                    <p className="text-xs text-muted-foreground">No procedure orders yet.</p>
                                )}

                                {/* The order composer — multi-pick + site/anesthesia per line + priority + requested date + note. */}
                                {encounterOpen && can('B5.9.create') && !procComposerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setProcComposerOpen(true)}>
                                        <Scissors className="mr-1.5 h-3.5 w-3.5" /> Order procedure
                                    </Button>
                                )}
                                {encounterOpen && can('B5.9.create') && procComposerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">New procedure requisition</div>
                                        <div>
                                            <Input
                                                value={procQuery}
                                                onChange={(e) => setProcQuery(e.target.value)}
                                                placeholder="Search the procedure catalogue…"
                                            />
                                            {procOptions.length > 0 && (
                                                <ul className="mt-1 max-h-40 overflow-y-auto rounded border bg-white">
                                                    {procOptions.map((p) => (
                                                        <li key={p.id}>
                                                            <button type="button" onClick={() => pickProc(p)}
                                                                className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                                {p.name}
                                                                <span className="ml-1 font-mono text-[10px] text-muted-foreground">{p.code}</span>
                                                                <span className="ml-1 text-[10px] text-muted-foreground">
                                                                    {p.category?.replace('_', ' ')}{p.duration ? ` · ${p.duration} min` : ''}
                                                                    {p.theatre ? ' · theatre' : ''}{p.consent ? ' · consent' : ''}
                                                                </span>
                                                                {p.price != null
                                                                    ? <span className="ml-2 text-xs text-muted-foreground">· {formatCurrency(p.price)}</span>
                                                                    : <span className="ml-2 text-[10px] text-amber-700">· unpriced</span>}
                                                            </button>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>

                                        {pickedProcs.length > 0 && (
                                            <div className="space-y-1">
                                                {pickedProcs.map((p) => (
                                                    <div key={p.id} className="flex items-center gap-2 rounded border bg-white px-2.5 py-1.5">
                                                        <Badge variant="secondary" className="gap-1 text-xs">{p.name}</Badge>
                                                        {p.price != null
                                                            ? <Badge variant="outline" className="text-[10px] tabular-nums">{formatCurrency(p.price)}</Badge>
                                                            : <Badge variant="warning" className="text-[10px]">no price</Badge>}
                                                        <Input className="h-7 w-28 text-xs" placeholder="site…"
                                                            value={p.site}
                                                            onChange={(e) => procField(p.id, 'site', e.target.value)} />
                                                        <SearchableSelect className="h-7 w-24 text-xs" value={p.anesthesia}
                                                            placeholder="anaesthesia…"
                                                            onChange={(v) => procField(p.id, 'anesthesia', v)}
                                                            options={['none', 'local', 'regional', 'sedation', 'general']} />
                                                        <SearchableSelect className="h-7 flex-1 text-xs" value={p.diagnosis_id}
                                                            placeholder="indication (dx)…"
                                                            onChange={(v) => procField(p.id, 'diagnosis_id', v)}
                                                            options={activeDx.map((d) => ({ value: d.id, label: d.label }))} />
                                                        <button type="button" onClick={() => dropProc(p.id)}
                                                            className="text-muted-foreground hover:text-foreground">
                                                            <X className="h-3.5 w-3.5" />
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>
                                        )}

                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-4">
                                            <SearchableSelect value={procForm.data.priority}
                                                onChange={(v) => procForm.setData('priority', v)}
                                                options={[['routine', 'routine'], ['urgent', 'urgent'], ['stat', 'STAT']]} />
                                            <DatePicker clearable value={procForm.data.requested_for}
                                                onChange={(d) => procForm.setData('requested_for', d)}
                                                placeholder="Requested date" />
                                            <div className="sm:col-span-2">
                                                <Input placeholder="Clinical note for the procedure room (optional)"
                                                    value={procForm.data.clinical_note}
                                                    onChange={(e) => procForm.setData('clinical_note', e.target.value)} />
                                            </div>
                                        </div>

                                        {(procForm.errors.procedures || procForm.errors.priority || procForm.errors.requested_for) && (
                                            <p className="text-xs text-red-600">
                                                {procForm.errors.procedures ?? procForm.errors.priority ?? procForm.errors.requested_for}
                                            </p>
                                        )}
                                        <div className="flex items-center gap-2">
                                            <Button size="sm" onClick={submitProc}
                                                disabled={procForm.processing || pickedProcs.length === 0}>
                                                Send order ({pickedProcs.length})
                                            </Button>
                                            <Button size="sm" variant="outline"
                                                onClick={() => { setProcComposerOpen(false); setPickedProcs([]); procForm.reset(); procForm.clearErrors(); }}>
                                                Cancel
                                            </Button>
                                            {pickedProcs.length > 0 && (
                                                <span className="ml-auto text-xs text-muted-foreground">
                                                    Order total:
                                                    <span className="ml-1 font-semibold tabular-nums text-foreground">
                                                        {formatCurrency(pickedProcs.reduce((s, p) => s + (p.price ?? 0), 0))}
                                                    </span>
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                )}
                                {!encounterOpen && procedureOrders.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}

                                {procGrandTotal > 0 && (
                                    <div className="flex items-center justify-end gap-6 rounded-md border bg-muted/40 px-4 py-2.5">
                                        <span className="text-sm text-muted-foreground">
                                            Total across procedure orders — the catalogue list price per procedure.
                                        </span>
                                        <span className="text-base font-semibold tabular-nums">{formatCurrency(procGrandTotal)}</span>
                                    </div>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.10 — referral letters: compose → send (dx
                        freezes into the issued document) → print.
                        Response tracking lives in B3.6. */}
                    <Section title="Referral letters" icon={Send} count={referralLetters.length || null}>
                        {!can('B5.10.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view referral letters.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {referralLetters.map((r) => (
                                    <article key={r.id}
                                        className={cn('rounded-md border p-4',
                                            r.status === 'cancelled' ? 'border-dashed opacity-75' : 'border-emerald-200 bg-emerald-50/30')}>
                                        <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant={r.status === 'cancelled' ? 'destructive'
                                                    : r.status === 'draft' ? 'warning'
                                                    : r.status === 'sent' ? 'info' : 'success'}
                                                    className="text-[10px]">{r.status}</Badge>
                                                <Badge variant={r.urgency === 'emergency' ? 'destructive' : r.urgency === 'urgent' ? 'warning' : 'secondary'}
                                                    className="text-[10px]">{r.urgency}</Badge>
                                                <span className="font-mono text-xs font-medium">{r.number}</span>
                                                <span className="text-[10px] text-muted-foreground">
                                                    {r.issued_by}{r.sent_at ? ` · sent ${formatDateTime(r.sent_at)}` : ''}
                                                </span>
                                            </div>
                                            <div className="flex items-center gap-1">
                                                {r.status === 'draft' && encounterOpen && can('B5.10.edit') && (
                                                    <Button size="sm" onClick={() => sendLetter(r.id)}>Send &amp; issue</Button>
                                                )}
                                                {r.status !== 'cancelled' && (
                                                    <Button size="sm" variant="outline" asChild>
                                                        <a href={url(`referral-letters/${r.id}/print`)} target="_blank" rel="noreferrer">
                                                            <Printer className="mr-1.5 h-3.5 w-3.5" /> Letter
                                                        </a>
                                                    </Button>
                                                )}
                                                {['draft', 'sent'].includes(r.status) && encounterOpen && can('B5.10.edit')
                                                    && cancelFor !== `letter-${r.id}` && (
                                                    <Button size="sm" variant="ghost" className="text-red-600"
                                                        onClick={() => setCancelFor(`letter-${r.id}`)}>Cancel</Button>
                                                )}
                                            </div>
                                        </header>

                                        <div className="text-sm">
                                            <span className="font-medium">To:</span> {r.to}
                                            {r.specialty && <span className="text-muted-foreground"> ({r.specialty})</span>}
                                            <span className="mx-2 text-muted-foreground">·</span>
                                            <span className="font-medium">Reason:</span> {r.reason}
                                            {r.reason_detail && <span className="text-muted-foreground"> — {r.reason_detail}</span>}
                                        </div>
                                        {r.diagnoses.length > 0 && (
                                            <div className="mt-1 flex flex-wrap gap-1">
                                                {r.diagnoses.map((d) => (
                                                    <Badge key={d} variant="outline" className="text-[10px]">{d}</Badge>
                                                ))}
                                            </div>
                                        )}
                                        {r.clinical_summary && (
                                            <p className="mt-1.5 text-xs italic text-muted-foreground">“{r.clinical_summary}”</p>
                                        )}
                                        {r.status === 'cancelled' && (
                                            <p className="mt-1 text-[10px] text-red-700">
                                                Cancelled by {r.cancelled_by}{r.cancellation_reason ? ` — ${r.cancellation_reason}` : ''}
                                            </p>
                                        )}
                                        {cancelFor === `letter-${r.id}` && (
                                            <CancelBox form={refCancelForm} required onConfirm={() => cancelLetter(r.id)} onClose={() => setCancelFor(null)} />
                                        )}
                                    </article>
                                ))}

                                {referralLetters.length === 0 && !refComposerOpen && (
                                    <p className="text-xs text-muted-foreground">No referral letters yet.</p>
                                )}

                                {/* The composer — destination + specialty + urgency + reason + summary. */}
                                {encounterOpen && can('B5.10.create') && !refComposerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setRefComposerOpen(true)}>
                                        <Send className="mr-1.5 h-3.5 w-3.5" /> Write referral letter
                                    </Button>
                                )}
                                {encounterOpen && can('B5.10.create') && refComposerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">New referral letter</div>

                                        {/* Destination — catalogue pick or free-text facility. */}
                                        {refDest ? (
                                            <div className="flex items-center gap-2 rounded border bg-white px-2.5 py-1.5">
                                                <Badge variant="secondary" className="gap-1 text-xs">{refDest.name}</Badge>
                                                <span className="text-[10px] text-muted-foreground">
                                                    {refDest.type}{refDest.level ? ` · ${refDest.level}` : ''}{refDest.location ? ` · ${refDest.location}` : ''}
                                                </span>
                                                <button type="button" className="ml-auto text-muted-foreground hover:text-foreground"
                                                    onClick={() => { setRefDest(null); refForm.setData('referrer_id', ''); }}>
                                                    <X className="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        ) : (
                                            <div>
                                                <Input value={refQuery} onChange={(e) => setRefQuery(e.target.value)}
                                                    placeholder="Search referring facilities…" />
                                                {refOptions.length > 0 && (
                                                    <ul className="mt-1 max-h-40 overflow-y-auto rounded border bg-white">
                                                        {refOptions.map((r) => (
                                                            <li key={r.id}>
                                                                <button type="button" onClick={() => pickDest(r)}
                                                                    className="w-full px-3 py-1.5 text-left text-sm hover:bg-accent">
                                                                    {r.name}
                                                                    <span className="ml-1 font-mono text-[10px] text-muted-foreground">{r.code}</span>
                                                                    <span className="ml-1 text-[10px] text-muted-foreground">
                                                                        {r.type}{r.location ? ` · ${r.location}` : ''}
                                                                    </span>
                                                                </button>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                )}
                                                <div className="mt-1.5">
                                                    <Input placeholder="…or type a facility name (unlisted)"
                                                        value={refForm.data.facility_name}
                                                        onChange={(e) => refForm.setData('facility_name', e.target.value)} />
                                                </div>
                                            </div>
                                        )}

                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            <SearchableSelect value={refForm.data.specialty_id}
                                                placeholder="Specialty…"
                                                onChange={(v) => refForm.setData('specialty_id', v)}
                                                options={referralMeta.specialties.map((s) => ({ value: s.id, label: s.label }))} />
                                            <SearchableSelect value={refForm.data.urgency}
                                                onChange={(v) => refForm.setData('urgency', v)}
                                                options={['routine', 'urgent', 'emergency']} />
                                            <SearchableSelect value={refForm.data.referral_reason_id}
                                                placeholder="Reason (catalogue)…"
                                                onChange={(v) => refForm.setData('referral_reason_id', v)}
                                                options={referralMeta.reasons.map((r) => ({ value: r.id, label: r.label }))} />
                                        </div>

                                        <Input placeholder="Reason detail / own reason (required if no catalogue reason picked)"
                                            value={refForm.data.reason}
                                            onChange={(e) => refForm.setData('reason', e.target.value)} />
                                        <Textarea rows={3} placeholder="Clinical summary for the receiving clinician…"
                                            value={refForm.data.clinical_summary}
                                            onChange={(e) => refForm.setData('clinical_summary', e.target.value)} />

                                        {Object.keys(refForm.errors).length > 0 && (
                                            <p className="text-xs text-red-600">{Object.values(refForm.errors)[0]}</p>
                                        )}
                                        <div className="flex gap-2">
                                            <Button size="sm" onClick={submitLetter} disabled={refForm.processing}>
                                                Save letter
                                            </Button>
                                            <Button size="sm" variant="outline"
                                                onClick={() => { setRefComposerOpen(false); setRefDest(null); refForm.reset(); refForm.clearErrors(); }}>
                                                Cancel
                                            </Button>
                                        </div>
                                    </div>
                                )}
                                {!encounterOpen && referralLetters.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.11 — medical certificates / sick notes: issue
                        from an A5.17 template → print. Issued paperwork
                        is never edited — cancel + issue a corrected
                        one (D-9). */}
                    <Section title="Certificates" icon={Stamp} count={certificates.length || null}>
                        {!can('B5.11.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view certificates.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {certificates.map((c) => (
                                    <article key={c.id}
                                        className={cn('rounded-md border p-4',
                                            c.status === 'cancelled' ? 'border-dashed opacity-75' : 'border-emerald-200 bg-emerald-50/30')}>
                                        <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant={c.status === 'cancelled' ? 'destructive' : 'success'}
                                                    className="text-[10px]">{c.status}</Badge>
                                                <Badge variant="secondary" className="text-[10px]">{c.type}</Badge>
                                                <span className="font-mono text-xs font-medium">{c.number}</span>
                                                <span className="text-[10px] text-muted-foreground">
                                                    {c.issued_by}{c.issued_at ? ` · ${formatDateTime(c.issued_at)}` : ''}
                                                </span>
                                            </div>
                                            <div className="flex items-center gap-1">
                                                {c.status !== 'cancelled' && (
                                                    <Button size="sm" variant="outline" asChild>
                                                        <a href={url(`certificates/${c.id}/print`)} target="_blank" rel="noreferrer">
                                                            <Printer className="mr-1.5 h-3.5 w-3.5" /> Certificate
                                                        </a>
                                                    </Button>
                                                )}
                                                {c.status === 'issued' && encounterOpen && can('B5.11.edit')
                                                    && cancelFor !== `cert-${c.id}` && (
                                                    <Button size="sm" variant="ghost" className="text-red-600"
                                                        onClick={() => setCancelFor(`cert-${c.id}`)}>Cancel</Button>
                                                )}
                                            </div>
                                        </header>

                                        <div className="text-sm font-medium">{c.title}</div>
                                        {c.validity && (
                                            <div className="mt-0.5 text-xs text-muted-foreground">
                                                Rest period: <span className="font-medium text-foreground">{c.validity}</span>
                                            </div>
                                        )}
                                        {c.diagnoses.length > 0 && (
                                            <div className="mt-1 flex flex-wrap gap-1">
                                                {c.diagnoses.map((d) => (
                                                    <Badge key={d} variant="outline" className="text-[10px]">{d}</Badge>
                                                ))}
                                            </div>
                                        )}
                                        {c.status === 'cancelled' && (
                                            <p className="mt-1 text-[10px] text-red-700">
                                                Cancelled by {c.cancelled_by}{c.cancellation_reason ? ` — ${c.cancellation_reason}` : ''}
                                            </p>
                                        )}
                                        {cancelFor === `cert-${c.id}` && (
                                            <CancelBox form={certCancelForm} required onConfirm={() => cancelCert(c.id)} onClose={() => setCancelFor(null)} />
                                        )}
                                    </article>
                                ))}

                                {certificates.length === 0 && !certComposerOpen && (
                                    <p className="text-xs text-muted-foreground">No certificates issued.</p>
                                )}

                                {/* The composer — template pick prefills type/title/body/rest
                                    days; everything stays editable before issue. */}
                                {encounterOpen && can('B5.11.create') && !certComposerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setCertComposerOpen(true)}>
                                        <Stamp className="mr-1.5 h-3.5 w-3.5" /> Issue certificate
                                    </Button>
                                )}
                                {encounterOpen && can('B5.11.create') && certComposerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">New certificate</div>

                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            <SearchableSelect value={certForm.data.certificate_template_id}
                                                placeholder="Template…"
                                                onChange={(v) => pickTemplate(v)}
                                                options={certMeta.templates.map((t) => ({ value: t.id, label: t.label }))} />
                                            <SearchableSelect value={certForm.data.cert_type}
                                                onChange={(v) => certForm.setData('cert_type', v)}
                                                options={certMeta.types.map((t) => ({ value: t.id, label: t.label }))} />
                                            <Input placeholder="Certificate title (e.g. Sick Leave Certificate)"
                                                value={certForm.data.title}
                                                onChange={(e) => certForm.setData('title', e.target.value)} />
                                        </div>

                                        <Textarea rows={4} placeholder="Certificate body — 'This is to certify that…'"
                                            value={certForm.data.body}
                                            onChange={(e) => certForm.setData('body', e.target.value)} />

                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            <div>
                                                <div className="mb-1 text-[10px] font-medium text-muted-foreground">Rest from</div>
                                                <DatePicker clearable value={certForm.data.valid_from}
                                                    onChange={(d) => certForm.setData('valid_from', d)} />
                                            </div>
                                            <div>
                                                <div className="mb-1 text-[10px] font-medium text-muted-foreground">To (inclusive)</div>
                                                <DatePicker clearable value={certForm.data.valid_to}
                                                    onChange={(d) => certForm.setData('valid_to', d)} />
                                            </div>
                                            <label className="mt-4 flex items-center gap-2 text-xs text-muted-foreground">
                                                <Checkbox checked={certForm.data.attach_diagnoses}
                                                    onChange={(e) => certForm.setData('attach_diagnoses', e.target.checked)} />
                                                Attach active diagnoses to the certificate
                                            </label>
                                        </div>

                                        {Object.keys(certForm.errors).length > 0 && (
                                            <p className="text-xs text-red-600">{Object.values(certForm.errors)[0]}</p>
                                        )}
                                        <div className="flex gap-2">
                                            <Button size="sm" onClick={submitCert} disabled={certForm.processing}>
                                                Issue certificate
                                            </Button>
                                            <Button size="sm" variant="outline"
                                                onClick={() => { setCertComposerOpen(false); certForm.reset(); certForm.clearErrors(); }}>
                                                Cancel
                                            </Button>
                                        </div>
                                    </div>
                                )}
                                {!encounterOpen && certificates.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}
                            </div>
                        )}
                    </Section>

                    {/* B5.12 — review plans: recommend "back in N days"
                        → optionally slot into a real B2.x appointment
                        (source consult). Done derives from the linked
                        booking completing. */}
                    <Section title="Follow-up" icon={CalendarClock} count={followUps.length || null}>
                        {!can('B5.12.view') ? (
                            <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" /> You don't have permission to view follow-ups.
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {followUps.map((f) => (
                                    <article key={f.id}
                                        className={cn('rounded-md border p-4',
                                            f.status === 'cancelled' ? 'border-dashed opacity-75' : 'border-emerald-200 bg-emerald-50/30')}>
                                        <header className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge variant={f.status === 'cancelled' ? 'destructive'
                                                    : f.status === 'done' ? 'success'
                                                    : f.status === 'booked' ? 'info' : 'warning'}
                                                    className="text-[10px]">{f.status}</Badge>
                                                <span className="font-mono text-xs font-medium">{f.number}</span>
                                                <span className="text-xs font-medium">
                                                    Review {formatDate(f.review_date)}
                                                    {f.interval_days ? ` (in ${f.interval_days} d)` : ''}
                                                </span>
                                                <span className="text-[10px] text-muted-foreground">by {f.recommended_by}</span>
                                            </div>
                                            <div className="flex items-center gap-1">
                                                {/* Book/cancel ride the plan's own status — a
                                                    planned review stays bookable after the
                                                    visit closes (it's next week's work). */}
                                                {f.stored_status === 'planned' && can('B5.12.edit')
                                                    && bookFor !== f.id && (
                                                    <Button size="sm" onClick={() => openBooker(f)}>Book slot</Button>
                                                )}
                                                {['planned', 'booked'].includes(f.stored_status) && can('B5.12.edit')
                                                    && cancelFor !== `fu-${f.id}` && (
                                                    <Button size="sm" variant="ghost" className="text-red-600"
                                                        onClick={() => setCancelFor(`fu-${f.id}`)}>Cancel</Button>
                                                )}
                                            </div>
                                        </header>

                                        <div className="text-sm">
                                            <span className="font-medium">Reason:</span> {f.reason}
                                            {f.doctor && <span className="text-muted-foreground"> · with {f.doctor}</span>}
                                        </div>
                                        {f.appointment_number && (
                                            <div className="mt-0.5 text-xs text-muted-foreground">
                                                Booked: <span className="font-mono">{f.appointment_number}</span> · {f.appointment_at}
                                            </div>
                                        )}
                                        {f.instructions && (
                                            <p className="mt-1 text-xs italic text-muted-foreground">“{f.instructions}”</p>
                                        )}
                                        {f.status === 'cancelled' && (
                                            <p className="mt-1 text-[10px] text-red-700">
                                                Cancelled by {f.cancelled_by}{f.cancellation_reason ? ` — ${f.cancellation_reason}` : ''}
                                            </p>
                                        )}

                                        {/* Inline booker — doctor + date → live slot chips. */}
                                        {bookFor === f.id && (
                                            <div className="mt-3 space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                                <div className="text-xs font-medium text-muted-foreground">Slot the review</div>
                                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                    <SearchableSelect value={bookForm.data.doctor_profile_id}
                                                        placeholder="Doctor…"
                                                        onChange={(v) => bookForm.setData('doctor_profile_id', v)}
                                                        options={fuMeta.doctors.map((d) => ({ value: d.id, label: d.label }))} />
                                                    <DatePicker clearable value={bookForm.data.date}
                                                        onChange={(d) => bookForm.setData('date', d)} />
                                                </div>
                                                {fuSlots?.holiday && (
                                                    <p className="text-xs text-amber-700">Selected date is a holiday — slots may be unavailable.</p>
                                                )}
                                                {fuSlots && (
                                                    fuSlots.slots.length === 0
                                                        ? <p className="text-xs text-muted-foreground">No session covers this date.</p>
                                                        : (
                                                            <div className="flex flex-wrap gap-1.5">
                                                                {fuSlots.slots.map((s) => (
                                                                    <button key={s.start} type="button"
                                                                        disabled={!s.available}
                                                                        onClick={() => bookForm.setData('start_time', s.start)}
                                                                        className={cn('rounded border px-2 py-1 text-xs',
                                                                            bookForm.data.start_time === s.start
                                                                                ? 'border-teal-600 bg-teal-600 text-white'
                                                                                : s.available ? 'hover:bg-accent' : 'opacity-40 line-through')}>
                                                                        {s.start}
                                                                    </button>
                                                                ))}
                                                            </div>
                                                        )
                                                )}
                                                {Object.keys(bookForm.errors).length > 0 && (
                                                    <p className="text-xs text-red-600">{Object.values(bookForm.errors)[0]}</p>
                                                )}
                                                <div className="flex gap-2">
                                                    <Button size="sm" onClick={() => bookFollowUp(f.id)}
                                                        disabled={bookForm.processing || !bookForm.data.start_time}>
                                                        Confirm booking
                                                    </Button>
                                                    <Button size="sm" variant="outline" onClick={() => { setBookFor(null); bookForm.clearErrors(); }}>
                                                        Close
                                                    </Button>
                                                </div>
                                            </div>
                                        )}
                                        {cancelFor === `fu-${f.id}` && (
                                            <CancelBox form={fuCancelForm} required onConfirm={() => cancelFollowUp(f.id)} onClose={() => setCancelFor(null)} />
                                        )}
                                    </article>
                                ))}

                                {followUps.length === 0 && !fuComposerOpen && (
                                    <p className="text-xs text-muted-foreground">No follow-up planned.</p>
                                )}

                                {/* The recommender — quick interval chips or an explicit date. */}
                                {encounterOpen && can('B5.12.create') && !fuComposerOpen && (
                                    <Button size="sm" variant="outline" onClick={() => setFuComposerOpen(true)}>
                                        <CalendarClock className="mr-1.5 h-3.5 w-3.5" /> Plan follow-up
                                    </Button>
                                )}
                                {encounterOpen && can('B5.12.create') && fuComposerOpen && (
                                    <div className="space-y-2 rounded-md border border-teal-200 bg-teal-50/40 p-3">
                                        <div className="text-xs font-medium text-muted-foreground">Review plan</div>
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-xs text-muted-foreground">In</span>
                                            {[7, 14, 28, 90].map((d) => (
                                                <button key={d} type="button" onClick={() => quickPick(d)}
                                                    className={cn('rounded border px-2 py-1 text-xs',
                                                        Number(fuForm.data.interval_days) === d
                                                            ? 'border-teal-600 bg-teal-600 text-white' : 'hover:bg-accent')}>
                                                    {d} d
                                                </button>
                                            ))}
                                            <DatePicker clearable className="w-auto" value={fuForm.data.review_date}
                                                onChange={(v) => fuForm.setData((d) => ({ ...d, review_date: v, interval_days: '' }))} />
                                        </div>
                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                            <SearchableSelect value={fuForm.data.doctor_profile_id}
                                                placeholder="Review with (any doctor)…"
                                                onChange={(v) => fuForm.setData('doctor_profile_id', v)}
                                                options={fuMeta.doctors.map((d) => ({ value: d.id, label: d.label }))} />
                                            <Input placeholder="Reason — e.g. wound check, BP review"
                                                value={fuForm.data.reason}
                                                onChange={(e) => fuForm.setData('reason', e.target.value)} />
                                        </div>
                                        <Textarea rows={2} placeholder="Instructions for the visit (optional) — bring reports, fasting…"
                                            value={fuForm.data.instructions}
                                            onChange={(e) => fuForm.setData('instructions', e.target.value)} />

                                        {Object.keys(fuForm.errors).length > 0 && (
                                            <p className="text-xs text-red-600">{Object.values(fuForm.errors)[0]}</p>
                                        )}
                                        <div className="flex gap-2">
                                            <Button size="sm" onClick={submitFollowUp} disabled={fuForm.processing}>
                                                Save plan
                                            </Button>
                                            <Button size="sm" variant="outline"
                                                onClick={() => { setFuComposerOpen(false); fuForm.reset(); fuForm.clearErrors(); }}>
                                                Cancel
                                            </Button>
                                        </div>
                                    </div>
                                )}
                                {!encounterOpen && followUps.length === 0 && (
                                    <p className="text-xs text-muted-foreground">Encounter closed.</p>
                                )}
                            </div>
                        )}
                    </Section>

                </div>
            </div>
        </AppLayout>
    );
}
