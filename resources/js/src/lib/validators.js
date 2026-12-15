import { z } from 'zod';

/**
 * Shared Zod validators — reuse across all forms so validation
 * rules stay consistent (paired with react-hook-form resolvers).
 */
export const phoneSchema = z
    .string()
    .regex(/^\+?[0-9\s\-()]{7,20}$/, 'Enter a valid phone number');

export const emailSchema = z.string().email('Enter a valid email address');

export const requiredString = (label = 'This field') =>
    z.string().min(1, `${label} is required`);

export const moneySchema = z.coerce.number().min(0, 'Amount cannot be negative');

export const dateSchema = z.coerce.date();

export const patientSchema = z.object({
    first_name: requiredString('First name'),
    last_name: requiredString('Last name'),
    gender: z.enum(['male', 'female', 'other']),
    date_of_birth: dateSchema,
    phone: phoneSchema,
    email: emailSchema.optional().or(z.literal('')),
    national_id: z.string().optional(),
    address: z.string().optional(),
});

export const appointmentSchema = z.object({
    patient_id: z.coerce.number().positive('Select a patient'),
    doctor_id: z.coerce.number().positive('Select a doctor'),
    scheduled_at: dateSchema,
    reason: z.string().optional(),
});
