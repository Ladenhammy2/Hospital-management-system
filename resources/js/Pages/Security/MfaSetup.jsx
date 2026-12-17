import InputError from '@/Components/InputError';
import { useForm } from '@inertiajs/react';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { ShieldCheck, KeyRound } from 'lucide-react';

export default function MfaSetup({ mfaEnabled, mfaRequired, secret, otpauthUri, recoveryCodes }) {
    const enable = useForm({ code: '' });
    const disable = useForm({ current_password: '' });
    const regen = useForm({ current_password: '' });

    return (
        <AppLayout
            title="Two-Factor Authentication"
            description="Secure your account with a one-time code from an authenticator app."
        >
            <div className="mx-auto max-w-lg rounded-lg border bg-white p-6 shadow-sm">
                <div className="mb-4 flex items-center gap-3">
                    <div className="flex h-10 w-10 items-center justify-center rounded-md bg-[#e0f4f7]">
                        <ShieldCheck className="h-5 w-5 text-[#0aa9bc]" />
                    </div>
                    <div>
                        <h2 className="font-semibold text-gray-800">
                            {mfaEnabled ? 'Two-factor is ON' : 'Set up two-factor authentication'}
                        </h2>
                        <p className="text-xs text-gray-500">
                            {mfaRequired
                                ? 'Required for your role.'
                                : 'Adds a second check at sign-in.'}
                        </p>
                    </div>
                </div>

                {!mfaEnabled && (
                    <>
                        <div className="mb-4 rounded-md bg-gray-50 p-4">
                            <p className="mb-2 text-xs font-medium text-gray-500">
                                1. Add this key to your authenticator app
                            </p>
                            <p className="break-all rounded bg-white px-3 py-2 font-mono text-sm text-gray-800 ring-1 ring-gray-200">
                                {secret}
                            </p>
                            <p className="mt-2 break-all text-[11px] text-gray-400">{otpauthUri}</p>
                        </div>

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                enable.post(route('mfa.enable'), { preserveScroll: true });
                            }}
                            className="space-y-3"
                        >
                            <div>
                                <label className="mb-1 block text-xs font-medium text-gray-500">
                                    2. Enter the 6-digit code to confirm
                                </label>
                                <Input
                                    type="text"
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    value={enable.data.code}
                                    onChange={(e) => enable.setData('code', e.target.value)}
                                    className="h-9 text-center tracking-[0.4em]"
                                    placeholder="123456"
                                />
                                <InputError message={enable.errors.code} className="mt-1" />
                            </div>
                            <Button
                                type="submit"
                                disabled={enable.processing}
                                className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold hover:bg-[#0894a5]"
                            >
                                Enable Two-Factor
                            </Button>
                        </form>
                    </>
                )}

                {mfaEnabled && recoveryCodes && (
                    <div className="mb-4 rounded-md bg-amber-50 p-4">
                        <p className="mb-2 flex items-center gap-1.5 text-xs font-semibold text-amber-800">
                            <KeyRound className="h-3.5 w-3.5" /> Recovery codes — shown once
                        </p>
                        <div className="grid grid-cols-2 gap-1 font-mono text-sm text-gray-800">
                            {recoveryCodes.map((c) => (
                                <span key={c} className="rounded bg-white px-2 py-1 ring-1 ring-amber-200">{c}</span>
                            ))}
                        </div>
                    </div>
                )}

                {mfaEnabled && (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            regen.post(route('mfa.recovery-codes'), { preserveScroll: true });
                        }}
                        className="space-y-3 border-t pt-4"
                    >
                        <div>
                            <label className="mb-1 block text-xs font-medium text-gray-500">
                                Confirm password to regenerate recovery codes
                            </label>
                            <Input
                                type="password"
                                autoComplete="current-password"
                                value={regen.data.current_password}
                                onChange={(e) => regen.setData('current_password', e.target.value)}
                                className="h-9"
                            />
                            <InputError message={regen.errors.current_password} className="mt-1" />
                            <p className="mt-1 text-[11px] text-gray-400">
                                Issues a new set — the previous codes stop working immediately.
                            </p>
                        </div>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={regen.processing}
                            className="h-9 w-full text-sm font-semibold"
                        >
                            Regenerate recovery codes
                        </Button>
                    </form>
                )}

                {mfaEnabled && !mfaRequired && (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            disable.delete(route('mfa.disable'), { preserveScroll: true });
                        }}
                        className="space-y-3 border-t pt-4"
                    >
                        <div>
                            <label className="mb-1 block text-xs font-medium text-gray-500">
                                Confirm password to disable
                            </label>
                            <Input
                                type="password"
                                autoComplete="current-password"
                                value={disable.data.current_password}
                                onChange={(e) => disable.setData('current_password', e.target.value)}
                                className="h-9"
                            />
                            <InputError message={disable.errors.current_password} className="mt-1" />
                        </div>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={disable.processing}
                            className="h-9 w-full text-sm font-semibold"
                        >
                            Disable Two-Factor
                        </Button>
                    </form>
                )}
            </div>
        </AppLayout>
    );
}
