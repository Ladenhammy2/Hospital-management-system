import { Link, useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { useNotifications } from '@/src/hooks/use-notifications';
import { Button } from '@/src/components/ui/buttons';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function VerifyEmail({ status }) {
    const { post, processing } = useForm({});
    const notifications = useNotifications();
    useEffect(() => { status === 'verification-link-sent' && notifications.success('A new verification link has been sent.'); }, [status]);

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
