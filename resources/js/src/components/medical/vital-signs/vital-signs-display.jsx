import { MetricCard } from '@/src/components/data-display/metric-card';

/**
 * Vitals grid — flags out-of-range values with warning/critical status.
 * vitals: { temperature, pulse, systolic, diastolic, respiratory_rate, spo2, weight, height }
 */
export function VitalSignsDisplay({ vitals }) {
    if (!vitals) return null;
    const bp = vitals.systolic && vitals.diastolic ? `${vitals.systolic}/${vitals.diastolic}` : '—';

    return (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <MetricCard label="Temp" value={vitals.temperature ?? '—'} unit="°C"
                status={vitals.temperature >= 38 ? 'warning' : 'normal'} />
            <MetricCard label="Pulse" value={vitals.pulse ?? '—'} unit="bpm"
                status={vitals.pulse > 100 || vitals.pulse < 60 ? 'warning' : 'normal'} />
            <MetricCard label="BP" value={bp} unit="mmHg"
                status={vitals.systolic >= 140 || vitals.systolic < 90 ? 'warning' : 'normal'} />
            <MetricCard label="SpO₂" value={vitals.spo2 ?? '—'} unit="%"
                status={vitals.spo2 && vitals.spo2 < 94 ? 'critical' : 'normal'} />
            <MetricCard label="Resp. rate" value={vitals.respiratory_rate ?? '—'} unit="/min" />
            <MetricCard label="Weight" value={vitals.weight ?? '—'} unit="kg" />
            <MetricCard label="Height" value={vitals.height ?? '—'} unit="cm" />
            <MetricCard label="BMI" value={bmi(vitals)} />
        </div>
    );
}

function bmi({ weight, height } = {}) {
    if (!weight || !height) return '—';
    return (weight / (height / 100) ** 2).toFixed(1);
}
