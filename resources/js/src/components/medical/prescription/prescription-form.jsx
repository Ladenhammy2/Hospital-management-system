import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';

const EMPTY_ITEM = { drug: '', dose: '', frequency: '', duration: '', quantity: '', instructions: '' };

/** Prescription line-item editor — drug, dose, frequency, duration rows. */
export function PrescriptionForm({ items = [EMPTY_ITEM], errors = {}, onChange }) {
    const update = (i, key, val) =>
        onChange(items.map((item, idx) => (idx === i ? { ...item, [key]: val } : item)));

    return (
        <div className="space-y-3">
            {items.map((item, i) => (
                <div key={i} className="grid grid-cols-12 items-end gap-2 rounded-md border p-3">
                    <FormField label="Drug" error={errors[`items.${i}.drug`]} className="col-span-4">
                        <Input value={item.drug} onChange={(e) => update(i, 'drug', e.target.value)} />
                    </FormField>
                    <FormField label="Dose" className="col-span-2">
                        <Input value={item.dose} placeholder="500mg" onChange={(e) => update(i, 'dose', e.target.value)} />
                    </FormField>
                    <FormField label="Frequency" className="col-span-2">
                        <Input value={item.frequency} placeholder="TDS" onChange={(e) => update(i, 'frequency', e.target.value)} />
                    </FormField>
                    <FormField label="Duration" className="col-span-2">
                        <Input value={item.duration} placeholder="5 days" onChange={(e) => update(i, 'duration', e.target.value)} />
                    </FormField>
                    <div className="col-span-2 flex justify-end">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            onClick={() => onChange(items.filter((_, idx) => idx !== i))}
                            disabled={items.length === 1}
                        >
                            <Trash2 className="h-4 w-4" />
                        </Button>
                    </div>
                </div>
            ))}
            <Button type="button" variant="outline" size="sm" onClick={() => onChange([...items, { ...EMPTY_ITEM }])}>
                <Plus /> Add item
            </Button>
        </div>
    );
}
