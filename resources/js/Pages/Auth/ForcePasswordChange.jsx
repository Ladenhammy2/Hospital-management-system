import InputError from '@/Components/InputError';
import { useForm } from '@inertiajs/react';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function ForcePasswordChange() {
    const { data, setData, put, processing, errors, reset } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = (e) => {
        e.preventDefault();
        put(route('password.change.update'), {
            onFinish: () => reset('current_password', 'password', 'password_confirmation'),
        });
    };

    return (
        <AuthLayout title="Change Password" subtitle="PASSWORD">
            <p className="mb-6 w-full max-w-xs text-center text-sm text-gray-500">
                You must set a new password before continuing.
            </p>

            <form onSubmit={submit} className="w-full max-w-xs space-y-4">
                <div>
                    <label
                        htmlFor="current_password"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        Current Password
                    </label>
                    <Input
                        id="current_password"
                        type="password"
                        name="current_password"
                        autoComplete="current-password"
                        autoFocus
                        value={data.current_password}
                        onChange={(e) => setData('current_password', e.target.value)}
                        className="h-9 border-gray-300 text-sm"
                    />
                    <InputError message={errors.current_password} className="mt-1" />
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
                    Update Password
                </Button>
            </form>
        </AuthLayout>
    );
}
