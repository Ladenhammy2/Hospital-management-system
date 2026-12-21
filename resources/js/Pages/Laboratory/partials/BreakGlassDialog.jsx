import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { FormField } from '@/src/components/ui/forms';
import { url } from '@/src/lib/url';

/** S-10 — the break-glass prompt. A mandatory reason buys a
 *  15-minute, single-record, read-only open of one restricted lab
 *  record; the grant is audited as BREAK-GLASS and the security
 *  officer is alerted. On success `onGranted` runs (usually a visit
 *  to the now-unlocked page). */
export default function BreakGlassDialog({ open, onOpenChange, target, id, what, onGranted }) {
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);

    const submit = () => {
        setBusy(true);
        router.post(url('laboratory/break-glass'), { target, id, reason }, {
            preserveState: false,
            onSuccess: () => {
                setReason('');
                onOpenChange(false);
                onGranted?.();
            },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={(v) => !v && onOpenChange(false)}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <ShieldAlert className="h-5 w-5 text-amber-600" /> Break-glass access
                    </DialogTitle>
                    <DialogDescription>
                        This is a restricted record{what ? ` — ${what}` : ''}. Opening it without the
                        restricted-data permission is an emergency step: your reason is logged,
                        the security officer is alerted, and the grant lasts 15 minutes for this
                        record only (read-only).
                    </DialogDescription>
                </DialogHeader>
                <FormField label="Emergency reason" required
                    hint="At least 10 characters — e.g. 'Critical result, covering clinician unavailable'">
                    <textarea
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        minLength={10}
                        maxLength={300}
                        rows={3}
                        className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                    />
                </FormField>
                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
                    <Button variant="destructive" disabled={busy || reason.trim().length < 10} onClick={submit}>
                        <ShieldAlert className="h-4 w-4" /> Open under break-glass
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
