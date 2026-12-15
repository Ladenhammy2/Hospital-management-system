import InputError from '@/Components/InputError';
import { useForm } from '@inertiajs/react';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function ResetPassword({ token, email }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        token: token,
        email: email,
        password: '',
        password_confirmation: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('password.store'), {
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <AuthLayout title="Reset Password" subtitle="RESET">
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
                        onChange={(e) => setData('email', e.target.value)}
                        className="h-9 border-gray-300 text-sm"
                    />
                    <InputError message={errors.email} className="mt-1" />
                </div>

                <div>
                    <label
                        htmlFor="password"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        New Password
                    </label>
                    <Input
                        id="password"
                        type="password"
                        name="password"
                        autoComplete="new-password"
                        autoFocus
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                        className="h-9 border-gray-300 text-sm"
                    />
                    <InputError message={errors.password} className="mt-1" />
                </div>

                <div>
                    <label
                        htmlFor="password_confirmation"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        Confirm New Password
                    </label>
                    <Input
                        id="password_confirmation"
                        type="password"
                        name="password_confirmation"
                        autoComplete="new-password"
                        value={data.password_confirmation}
                        onChange={(e) => setData('password_confirmation', e.target.value)}
                        className="h-9 border-gray-300 text-sm"
                    />
                    <InputError message={errors.password_confirmation} className="mt-1" />
                </div>

                <Button
                    type="submit"
                    disabled={processing}
                    className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold tracking-wide hover:bg-[#0894a5]"
                >
                    Reset Password
                </Button>
            </form>
        </AuthLayout>
    );
}
