import InputError from '@/Components/InputError';
import { Link, useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { useNotifications } from '@/src/hooks/use-notifications';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function ForgotPassword({ status }) {
    const notifications = useNotifications();
    useEffect(() => { status && notifications.success(status); }, [status]);
    const { data, setData, post, processing, errors } = useForm({
        email: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('password.email'));
    };

    return (
        <AuthLayout title="Forgot Password" subtitle="RESET">
            <p className="mb-6 w-full max-w-xs text-center text-sm text-gray-500">
                Forgot your password? Enter your email or mobile number and
                we'll send you a reset link.
            </p>



            <form onSubmit={submit} className="w-full max-w-xs space-y-4">
                <div>
                    <label
                        htmlFor="email"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        Mobile Number
                    </label>
                    <Input
                        id="email"
                        type="text"
                        name="email"
                        value={data.email}
                        autoComplete="username"
                        autoFocus
                        placeholder="Email or mobile number"
                        onChange={(e) => setData('email', e.target.value)}
                        className="h-9 border-gray-300 text-sm"
                    />
                    <InputError message={errors.email} className="mt-1" />
                </div>

                <Button
                    type="submit"
                    disabled={processing}
                    className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold tracking-wide hover:bg-[#0894a5]"
                >
                    Send Reset Link
                </Button>

                <p className="pt-1 text-center text-xs text-gray-500">
                    <Link
                        href={route('login')}
                        className="font-medium text-gray-600 underline-offset-2 hover:text-[#0aa9bc] hover:underline"
                    >
                        Back to Login
                    </Link>
                </p>
            </form>
        </AuthLayout>
    );
}
