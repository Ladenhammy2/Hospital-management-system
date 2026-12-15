import { Badge } from '@/src/components/ui/badges';
import { FormField } from '@/src/components/ui/forms';
import { Textarea } from '@/src/components/ui/inputs';

const MODALITIES = ['X-Ray', 'Ultrasound', 'CT Scan', 'MRI', 'Mammography', 'Fluoroscopy'];

/** Radiology request — modality pick + clinical indication. */
export function RadiologyRequestForm({ data, errors = {}, onChange }) {
    return (
        <div className="space-y-4">
            <FormField label="Modality" error={errors.modality} required>
                <div className="flex flex-wrap gap-1">
                    {MODALITIES.map((m) => (
                        <button key={m} type="button" onClick={() => onChange('modality', m)}>
                            <Badge variant={data.modality === m ? 'default' : 'outline'}>{m}</Badge>
                        </button>
                    ))}
                </div>
            </FormField>
            <FormField label="Body part / exam" error={errors.exam}>
                <Textarea
                    value={data.exam ?? ''}
                    onChange={(e) => onChange('exam', e.target.value)}
                    placeholder="e.g. Chest PA view"
                    rows={2}
                />
            </FormField>
            <FormField label="Clinical indication" error={errors.indication} required>
                <Textarea
                    value={data.indication ?? ''}
                    onChange={(e) => onChange('indication', e.target.value)}
                    rows={2}
                />
            </FormField>
        </div>
    );
}
