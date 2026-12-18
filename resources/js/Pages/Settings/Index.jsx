import { useEffect } from 'react';
import { useForm } from '@inertiajs/react';
import { Save } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { useNotifications } from '@/src/hooks/use-notifications';
import { usePermissions } from '@/src/hooks/use-permissions';

function Toggle({ label, hint, checked, onChange, disabled }) {
    return (
        <label className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
            <input
                type="checkbox"
                className="h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]"
                checked={checked}
                onChange={(e) => onChange(e.target.checked)}
                disabled={disabled}
            />
            <span>
                {label}
                {hint && <span className="block text-xs text-muted-foreground">{hint}</span>}
            </span>
        </label>
    );
}


const LANGUAGE_LABELS = { en: 'English', sw: 'Kiswahili', fr: 'French' };

// Settings rows may be stored as strings — '0' is truthy in JS.
const boolVal = (v) => v === true || v === 1 || v === '1';

/** A1.6 — Password policy & system settings (global). */
export default function Index({ values, currencies, languages, timezones, dateFormats, datetimeFormats }) {
    const { can } = usePermissions();
    const canEdit = can('A1.6.edit');

    const notifications = useNotifications();
    const form = useForm({
        security: {
            password_min_length: values['security.password_min_length'] ?? 8,
            password_require_uppercase: boolVal(values['security.password_require_uppercase']),
            password_require_lowercase: boolVal(values['security.password_require_lowercase']),
            password_require_number: boolVal(values['security.password_require_number']),
            password_require_symbol: boolVal(values['security.password_require_symbol']),
            password_expiry_days: values['security.password_expiry_days'] ?? 0,
            password_history: values['security.password_history'] ?? 5,
            password_check_breached: boolVal(values['security.password_check_breached']),
            max_failed_attempts: values['security.max_failed_attempts'] ?? 5,
            lockout_minutes: values['security.lockout_minutes'] ?? 15,
            session_idle_minutes: values['security.session_idle_minutes'] ?? 30,
            session_absolute_minutes: values['security.session_absolute_minutes'] ?? 720,
            single_session: boolVal(values['security.single_session']),
        },
        general: {
            currency: values['general.currency'] ?? 'KES',
            currency_symbol: values['general.currency_symbol'] ?? 'KSh',
            currency_decimals: values['general.currency_decimals'] ?? 2,
            language: values['general.language'] ?? 'en',
            timezone: values['general.timezone'] ?? 'Africa/Nairobi',
            date_format: values['general.date_format'] ?? 'd/m/Y',
            datetime_format: values['general.datetime_format'] ?? 'd/m/Y H:i',
        },
        finance: {
            year_start: values['finance.year_start'] ?? '',
        },
        pharmacy: {
            dispense_flow: values['pharmacy.dispense_flow'] ?? 'dispense_first',
        },
    });

    const sec = (key) => ({
        value: form.data.security[key],
        onChange: (e) => form.setData(`security.${key}`, e.target.type === 'number' ? e.target.valueAsNumber : e.target.value),
        disabled: !canEdit,
    });
    const gen = (key) => ({
        value: form.data.general[key],
        onChange: (e) => form.setData(`general.${key}`, e.target.type === 'number' ? e.target.valueAsNumber : e.target.value),
        disabled: !canEdit,
    });
    const sel = (key) => ({
        value: form.data.general[key],
        onChange: (v) => form.setData(`general.${key}`, v),
        disabled: !canEdit,
    });
    const err = (key) => form.errors[key];

    useEffect(() => { form.recentlySuccessful && notifications.success('Settings saved.'); }, [form.recentlySuccessful]);

    const submit = (e) => {
        e.preventDefault();
        form.put(route('settings.update'));
    };

    return (
        <AppLayout
            title="Settings"
            description="Global security rules and system defaults."
        >
            <form onSubmit={submit} className="space-y-6">
                <Section title="Password policy" description="Applied at the next password set or reset." grid>
                    <FormField label="Minimum length" required error={err('security.password_min_length')}>
                        <Input type="number" min={6} max={64} {...sec('password_min_length')} />
                    </FormField>
                    <FormField label="Password history" error={err('security.password_history')}
                        hint="Previous passwords that cannot be reused.">
                        <Input type="number" min={0} max={24} {...sec('password_history')} />
                    </FormField>
                    <FormField label="Expiry (days)" error={err('security.password_expiry_days')}
                        hint="0 means passwords never expire.">
                        <Input type="number" min={0} max={365} {...sec('password_expiry_days')} />
                    </FormField>
                    <div className="space-y-2 sm:col-span-2">
                        <Toggle label="Require upper-case letter" disabled={!canEdit}
                            checked={form.data.security.password_require_uppercase}
                            onChange={(v) => form.setData('security.password_require_uppercase', v)} />
                        <Toggle label="Require lower-case letter" disabled={!canEdit}
                            checked={form.data.security.password_require_lowercase}
                            onChange={(v) => form.setData('security.password_require_lowercase', v)} />
                        <Toggle label="Require number" disabled={!canEdit}
                            checked={form.data.security.password_require_number}
                            onChange={(v) => form.setData('security.password_require_number', v)} />
                        <Toggle label="Require symbol" disabled={!canEdit}
                            checked={form.data.security.password_require_symbol}
                            onChange={(v) => form.setData('security.password_require_symbol', v)} />
                        <Toggle label="Reject breached passwords" hint="Check new passwords against known breach lists."
                            disabled={!canEdit}
                            checked={form.data.security.password_check_breached}
                            onChange={(v) => form.setData('security.password_check_breached', v)} />
                    </div>
                </Section>

                <Section title="Login & sessions" description="Lockout and session lifetimes, in minutes." grid>
                    <FormField label="Max failed attempts" required error={err('security.max_failed_attempts')}
                        hint="Account locks after this many failures.">
                        <Input type="number" min={1} max={20} {...sec('max_failed_attempts')} />
                    </FormField>
                    <FormField label="Lockout minutes" required error={err('security.lockout_minutes')}
                        hint="Automatic unlock period.">
                        <Input type="number" min={1} max={1440} {...sec('lockout_minutes')} />
                    </FormField>
                    <FormField label="Idle timeout" required error={err('security.session_idle_minutes')}
                        hint="Log out after this many idle minutes.">
                        <Input type="number" min={5} max={1440} {...sec('session_idle_minutes')} />
                    </FormField>
                    <FormField label="Absolute session limit" required error={err('security.session_absolute_minutes')}
                        hint="Forced logout regardless of activity.">
                        <Input type="number" min={60} max={43200} {...sec('session_absolute_minutes')} />
                    </FormField>
                    <div className="sm:col-span-2">
                        <Toggle label="Single session" hint="A new sign-in ends all other sessions for that user."
                            disabled={!canEdit}
                            checked={form.data.security.single_session}
                            onChange={(v) => form.setData('security.single_session', v)} />
                    </div>
                </Section>

                <Section title="Regional defaults" description="Used for new records and all display formatting." grid>
                    <FormField label="Currency" required error={err('general.currency')}>
                        <SearchableSelect {...sel('currency')} options={currencies} />
                    </FormField>
                    <FormField label="Currency symbol" required error={err('general.currency_symbol')}>
                        <Input {...gen('currency_symbol')} maxLength={8} />
                    </FormField>
                    <FormField label="Decimal precision" required error={err('general.currency_decimals')}>
                        <Input type="number" min={0} max={4} {...gen('currency_decimals')} />
                    </FormField>
                    <FormField label="Language" required error={err('general.language')}>
                        <SearchableSelect {...sel('language')}
                            options={languages.map((l) => ({ value: l, label: LANGUAGE_LABELS[l] ?? l }))} />
                    </FormField>
                    <FormField label="Time zone" required error={err('general.timezone')} className="sm:col-span-2">
                        <SearchableSelect {...sel('timezone')} options={timezones} />
                    </FormField>
                    <FormField label="Date format" required error={err('general.date_format')}>
                        <SearchableSelect {...sel('date_format')} options={dateFormats} />
                    </FormField>
                    <FormField label="Date & time format" required error={err('general.datetime_format')}>
                        <SearchableSelect {...sel('datetime_format')} options={datetimeFormats} />
                    </FormField>
                </Section>

                <Section title="Financial" description="Used by billing and reports." grid>
                    <FormField label="Financial year start" required error={err('finance.year_start')}>
                        <Input type="date" value={form.data.finance.year_start}
                            onChange={(e) => form.setData('finance.year_start', e.target.value)}
                            disabled={!canEdit} />
                    </FormField>
                </Section>

                <Section title="Pharmacy" description="How dispensing interacts with payment." grid>
                    <FormField label="Dispense flow" required error={err('pharmacy.dispense_flow')}
                        hint="Dispense-first posts an unpaid invoice; pay-first requires payment with the dispense. Either way, a per-dispense payment can still be attached.">
                        <SearchableSelect value={form.data.pharmacy.dispense_flow}
                            onChange={(v) => form.setData('pharmacy.dispense_flow', v)}
                            disabled={!canEdit}
                            options={[
                                ['dispense_first', 'Dispense first — invoice settles later'],
                                ['pay_first', 'Pay first — payment required to dispense'],
                            ]} />
                    </FormField>
                </Section>

                {canEdit && (
                    <div className="flex items-center gap-3">
                        <Button type="submit" disabled={form.processing}>
                            <Save className="h-4 w-4" /> Save settings
                        </Button>


                    </div>
                )}
            </form>
        </AppLayout>
    );
}
