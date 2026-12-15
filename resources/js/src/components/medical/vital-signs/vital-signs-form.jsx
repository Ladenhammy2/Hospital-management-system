import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';

/**
 * Triage vitals capture form — keyboard-friendly order: tab through
 * fields, Enter submits. Fields map to the vitals JSON column.
 */
export function VitalSignsForm({ data, errors = {}, onChange, onSubmit, processing }) {
    const field = (key, label, unit, step = 'any') => (
        <FormField label={label} error={errors[key]}>
            <div className="flex items-center gap-2">
                <Input
                    type="number"
                    step={step}
                    value={data[key] ?? ''}
                    onChange={(e) => onChange(key, e.target.value)}
                />
                {unit && <span className="w-12 text-xs text-muted-foreground">{unit}</span>}
            </div>
        </FormField>
    );

    return (
        <form onSubmit={onSubmit} className="grid grid-cols-2 gap-4 sm:grid-cols-4">
            {field('temperature', 'Temperature', '°C')}
            {field('pulse', 'Pulse', 'bpm', '1')}
            {field('systolic', 'Systolic', 'mmHg', '1')}
            {field('diastolic', 'Diastolic', 'mmHg', '1')}
            {field('respiratory_rate', 'Resp. rate', '/min', '1')}
            {field('spo2', 'SpO₂', '%', '1')}
            {field('weight', 'Weight', 'kg')}
            {field('height', 'Height', 'cm')}
            <div className="col-span-full flex justify-end">
                <Button type="submit" disabled={processing}>Save vitals</Button>
            </div>
        </form>
    );
}
