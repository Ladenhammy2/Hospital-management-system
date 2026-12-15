import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import { Link, useForm } from '@inertiajs/react';
import { Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import AuthLayout from '@/src/components/layout/auth-layout/auth-layout';

export default function Login({ status, canResetPassword }) {
    const [showPassword, setShowPassword] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    return (
        <AuthLayout title="Login" subtitle="LOGIN">
            {status && (
                <div className="mb-4 w-full max-w-xs rounded-md bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-700">
                    {status}
                </div>
            )}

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

                <div>
                    <label
                        htmlFor="password"
                        className="mb-1 block text-xs font-medium text-gray-500"
                    >
                        Password
                    </label>
                    <div className="relative">
                        <Input
                            id="password"
                            type={showPassword ? 'text' : 'password'}
                            name="password"
                            value={data.password}
                            autoComplete="current-password"
                            placeholder="••••••••"
                            onChange={(e) => setData('password', e.target.value)}
                            className="h-9 border-gray-300 pr-9 text-sm"
                        />
                        <button
                            type="button"
                            onClick={() => setShowPassword((v) => !v)}
                            className="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600"
                            aria-label="Toggle password visibility"
                        >
                            {showPassword ? (
                                <EyeOff className="h-4 w-4" />
                            ) : (
                                <Eye className="h-4 w-4" />
                            )}
                        </button>
                    </div>
                    <InputError message={errors.password} className="mt-1" />
                </div>

                <div className="flex items-center justify-between text-xs">
                    <label className="flex items-center gap-1.5 text-gray-600">
                        <Checkbox
                            name="remember"
                            checked={data.remember}
                            onChange={(e) => setData('remember', e.target.checked)}
                        />
                        Remember me
                    </label>
                    {canResetPassword && (
                        <Link
                            href={route('password.request')}
                            className="text-gray-500 underline-offset-2 hover:text-[#0aa9bc] hover:underline"
                        >
                            Forgot Password?
                        </Link>
                    )}
                </div>

                <Button
                    type="submit"
                    disabled={processing}
                    className="h-9 w-full bg-[#0aa9bc] text-sm font-semibold tracking-wide hover:bg-[#0894a5]"
                >
                    Login
                </Button>
            </form>
        </AuthLayout>
    );
}
