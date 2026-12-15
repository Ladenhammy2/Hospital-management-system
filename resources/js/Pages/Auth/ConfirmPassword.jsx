import InputError from '@/Components/InputError';
import { useForm } from '@inertiajs/react';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function ConfirmPassword() {
    const { data, setData, post, processing, errors, reset } = useForm({
        password: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('password.confirm'), {
            onFinish: () => reset('password'),
        });
    };

    return (
        <AuthLayout title="Confirm Password" subtitle="SECURITY">
            <p className="mb-6 w-full max-w-xs text-center text-sm text-gray-500">
                This is a secure area. Please confirm your password before
                continuing.
            </p>

            <form onSubmit={submit} className="w-full max-w-xs space-y-4">
                <div>
                    <label
                        htmlFor="password"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        Password
                    </label>
                    <Input
                        id="password"
                        type="password"
                        name="password"
                        autoComplete="current-password"
                        autoFocus
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                        className="h-9 border-gray-300 text-sm"
                    />
                    <InputError message={errors.password} className="mt-1" />
                </div>

                <Button
                    type="submit"
                    disabled={processing}
                    className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold tracking-wide hover:bg-[#0894a5]"
                >
                    Confirm
                </Button>
            </form>
        </AuthLayout>
    );
}
