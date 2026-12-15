import { Card, CardContent } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { formatAge, formatDate } from '@/src/lib/formatters';

/** Patient summary card — demographics header used across clinical pages. */
export function PatientCard({ patient }) {
    if (!patient) return null;
    return (
        <Card>
            <CardContent className="flex items-center justify-between p-4">
                <div>
                    <p className="font-semibold">
                        {patient.first_name} {patient.last_name}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {patient.mrn} · {formatAge(patient.date_of_birth)} ·{' '}
                        <span className="capitalize">{patient.gender}</span>
                    </p>
                    <p className="text-sm text-muted-foreground">{patient.phone}</p>
                </div>
                <div className="text-right text-sm text-muted-foreground">
                    {patient.blood_group && <Badge variant="outline">{patient.blood_group}</Badge>}
                    {patient.registered_at && <p>Since {formatDate(patient.registered_at)}</p>}
                </div>
            </CardContent>
        </Card>
    );
}
