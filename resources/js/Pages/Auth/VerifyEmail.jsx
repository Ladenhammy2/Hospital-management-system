import { Link, useForm } from '@inertiajs/react';
import { Button } from '@/src/components/ui/buttons';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function VerifyEmail({ status }) {
    const { post, processing } = useForm({});

    const submit = (e) => {
        e.preventDefault();
        post(route('verification.send'));
    };

    return (
        <AuthLayout title="Verify Email" subtitle="VERIFY">
            <p className="mb-6 w-full max-w-xs text-center text-sm text-gray-500">
                Before getting started, please verify your email address by
                clicking the link we sent you. Didn't receive it? We can send
                another.
            </p>

            {status === 'verification-link-sent' && (
                <div className="mb-4 w-full max-w-xs rounded-md bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-700">
                    A new verification link has been sent.
                </div>
            )}

            <form onSubmit={submit} className="w-full max-w-xs space-y-4">
                <Button
                    type="submit"
                    disabled={processing}
                    className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold tracking-wide hover:bg-[#0894a5]"
                >
                    Resend Verification Email
                </Button>

                <p className="pt-1 text-center text-xs text-gray-500">
                    <Link
                        href={route('logout')}
                        method="post"
                        as="button"
                        className="font-medium text-gray-600 underline-offset-2 hover:text-[#0aa9bc] hover:underline"
                    >
                        Log Out
                    </Link>
                </p>
            </form>
        </AuthLayout>
    );
}
