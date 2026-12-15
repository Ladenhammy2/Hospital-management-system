import { FormField } from '@/src/components/ui/forms';
import { Textarea } from '@/src/components/ui/inputs';

/**
 * SOAP notes editor — chief complaint, examination findings,
 * assessment and plan for a consultation.
 */
export function EncounterNotes({ data, errors = {}, onChange }) {
    return (
        <div className="space-y-4">
            <FormField label="Chief complaint" error={errors.chief_complaint} required>
                <Textarea
                    value={data.chief_complaint ?? ''}
                    onChange={(e) => onChange('chief_complaint', e.target.value)}
                    rows={2}
                />
            </FormField>
            <FormField label="Examination findings" error={errors.examination}>
                <Textarea
                    value={data.examination ?? ''}
                    onChange={(e) => onChange('examination', e.target.value)}
                    rows={3}
                />
            </FormField>
            <FormField label="Assessment" error={errors.assessment}>
                <Textarea
                    value={data.assessment ?? ''}
                    onChange={(e) => onChange('assessment', e.target.value)}
                    rows={2}
                />
            </FormField>
            <FormField label="Plan" error={errors.plan}>
                <Textarea
                    value={data.plan ?? ''}
                    onChange={(e) => onChange('plan', e.target.value)}
                    rows={2}
                />
            </FormField>
        </div>
    );
}
