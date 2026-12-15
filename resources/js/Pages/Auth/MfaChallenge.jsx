import InputError from '@/Components/InputError';
import { Link, useForm } from '@inertiajs/react';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function MfaChallenge() {
    const { data, setData, post, processing, errors, reset } = useForm({
        code: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('mfa.challenge'), {
            onFinish: () => reset('code'),
        });
    };

    return (
        <AuthLayout title="Two-Factor Authentication" subtitle="SECURITY">
            <p className="mb-6 w-full max-w-xs text-center text-sm text-gray-500">
                Enter the 6-digit code from your authenticator app, or one of
                your recovery codes.
            </p>

            <form onSubmit={submit} className="w-full max-w-xs space-y-4">
                <div>
                    <label
                        htmlFor="code"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        Authentication Code
                    </label>
                    <Input
                        id="code"
                        type="text"
                        name="code"
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        autoFocus
                        value={data.code}
                        placeholder="123456"
                        onChange={(e) => setData('code', e.target.value)}
                        className="h-9 border-gray-300 text-center text-sm tracking-[0.4em]"
                    />
                    <InputError message={errors.code} className="mt-1" />
                </div>

                <Button
                    type="submit"
                    disabled={processing}
                    className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold tracking-wide hover:bg-[#0894a5]"
                >
                    Verify
                </Button>

                <p className="pt-1 text-center text-xs text-gray-500">
                    <Link
                        href={route('logout')}
                        method="post"
                        as="button"
                        className="font-medium text-gray-600 underline-offset-2 hover:text-[#0aa9bc] hover:underline"
                    >
                        Back to Login
                    </Link>
                </p>
            </form>
        </AuthLayout>
    );
}
