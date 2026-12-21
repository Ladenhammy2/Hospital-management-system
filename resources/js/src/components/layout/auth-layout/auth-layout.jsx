import { Head } from '@inertiajs/react';
import { useNotifications } from '@/src/hooks/use-notifications';
import {
    Activity,
    Ambulance,
    BedDouble,
    ClipboardList,
    FileText,
    FlaskConical,
    HeartPulse,
    Microscope,
    MonitorSmartphone,
    Pill,
    Stethoscope,
    Syringe,
} from 'lucide-react';

const RING_ICONS = [
    HeartPulse,
    Syringe,
    ClipboardList,
    Activity,
    FileText,
    BedDouble,
    Microscope,
    Ambulance,
    Pill,
    FlaskConical,
    MonitorSmartphone,
    Stethoscope,
];

/**
 * THE shared auth shell — split teal/gray background, two-tone HOSPITAL
 * title, centered card (form left, icon ring right). Every auth page
 * (login, forgot/reset password, verify) renders through this.
 */
export default function AuthLayout({ title, subtitle = 'LOGIN', children }) {
    useNotifications(); // flash + validation errors surface as toasts here too
    return (
        <div className="relative flex min-h-screen overflow-hidden font-sans">
            <Head title={title} />

            {/* Split background */}
            <div className="w-1/2 bg-[#0aa9bc]" />
            <div className="w-1/2 bg-[#f2f2f2]" />

            {/* Two-tone title spanning the split */}
            <div className="pointer-events-none absolute inset-x-0 top-6 hidden md:block">
                <div className="absolute left-0 top-0 h-full w-1/2 overflow-hidden">
                    <h1 className="absolute right-0 translate-x-1/2 whitespace-nowrap text-[6.5rem] font-light leading-none tracking-widest text-white">
                        HOSPITAL
                    </h1>
                </div>
                <div className="absolute left-1/2 top-0 h-full w-1/2 overflow-hidden">
                    <h1 className="absolute left-0 -translate-x-1/2 whitespace-nowrap text-[6.5rem] font-light leading-none tracking-widest text-[#0d7c8c]">
                        HOSPITAL
                    </h1>
                </div>
                <p className="absolute left-1/2 top-[7.25rem] ml-40 whitespace-nowrap text-2xl font-semibold tracking-[0.35em] text-gray-400">
                    {subtitle}
                </p>
            </div>

            {/* Center card */}
            <div className="absolute inset-0 flex items-center justify-center p-4 pt-32">
                <div className="grid min-h-[30rem] w-full max-w-4xl grid-cols-1 overflow-hidden rounded-sm bg-white shadow-2xl md:grid-cols-2">
                    {/* Form side */}
                    <div className="relative flex flex-col items-center justify-center px-10 py-12">
                        <div className="mb-8 text-center">
                            <h2 className="text-3xl font-extrabold tracking-wide text-[#0d7c8c]">
                                HOSPITAL
                            </h2>
                            <p className="text-sm tracking-widest text-gray-500">
                                Management Service
                            </p>
                        </div>

                        {children}

                        <p className="mt-12 text-[10px] text-gray-400">
                            Developed by: <span className="font-semibold">Clinic HMS</span>
                        </p>

                        <Skyline className="absolute bottom-0 left-0 right-0 h-10 text-[#0aa9bc] opacity-10" />
                    </div>

                    {/* Illustration side */}
                    <div className="relative hidden items-center justify-center bg-[#dff3f8] md:flex">
                        <div className="relative flex h-72 w-72 items-center justify-center rounded-full border border-[#9bd5e0]/60">
                            <div className="text-center">
                                <Stethoscope className="mx-auto mb-2 h-9 w-9 text-[#0d7c8c]" />
                                <p className="text-lg font-extrabold tracking-wide text-[#0d7c8c]">
                                    HOSPITAL
                                </p>
                                <p className="text-[10px] tracking-[0.25em] text-gray-500">
                                    MANAGEMENT SERVICE
                                </p>
                            </div>
                            {RING_ICONS.map((Icon, i) => {
                                const angle = (i / RING_ICONS.length) * 360;
                                return (
                                    <div
                                        key={i}
                                        className="absolute left-1/2 top-1/2"
                                        style={{
                                            transform: `rotate(${angle}deg) translateY(-9rem)`,
                                            transformOrigin: '0 0',
                                        }}
                                    >
                                        <div
                                            className="flex h-9 w-9 items-center justify-center rounded-full bg-white shadow-md"
                                            style={{ transform: `translate(-50%, -50%) rotate(${-angle}deg)` }}
                                        >
                                            <Icon className="h-[18px] w-[18px] text-[#0aa9bc]" />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                        <Skyline className="absolute bottom-0 left-0 right-0 h-10 text-[#0d7c8c] opacity-15" />
                    </div>
                </div>
            </div>
        </div>
    );
}

/** Faint city skyline silhouette used at the card's bottom edge. */
function Skyline({ className }) {
    const buildings = [14, 22, 18, 30, 16, 26, 20, 34, 12, 24, 18, 28, 15, 22];
    return (
        <svg
            className={className}
            viewBox="0 0 400 40"
            preserveAspectRatio="none"
            aria-hidden="true"
        >
            <g fill="currentColor">
                {buildings.map((h, i) => {
                    const w = 22 + ((i * 7) % 14);
                    const x = i * 28;
                    return <rect key={i} x={x} y={40 - h} width={w} height={h} />;
                })}
            </g>
        </svg>
    );
}
