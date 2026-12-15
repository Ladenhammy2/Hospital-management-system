import { Link, usePage } from '@inertiajs/react';
import {
    Bell,
    Building2,
    ChevronDown,
    LogOut,
    Moon,
    Plus,
    Search,
    Sun,
    WifiOff,
} from 'lucide-react';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/src/components/ui/dropdowns';
import { Input } from '@/src/components/ui/inputs';
import { useNetworkStatus } from '@/src/hooks/use-network-status';
import { usePermissions } from '@/src/hooks/use-permissions';
import { initials } from '@/src/components/utilities';
import { url } from '@/src/lib/url';
import { useTheme } from '@/src/providers/theme-provider';

/** Top bar — global search, quick action, notifications, account menu. */
export function Navbar() {
    const { auth, tenant } = usePage().props;
    const { theme, setTheme } = useTheme();
    const { isOnline } = useNetworkStatus();
    const { can } = usePermissions();
    const user = auth?.user;

    return (
        <header className="flex h-16 items-center gap-4 border-b bg-white px-6 dark:bg-card">
            <div className="relative w-full max-w-sm">
                <Search className="absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
                <Input
                    placeholder="Search here..."
                    className="h-10 rounded-full border-gray-200 bg-gray-50 pl-10 text-sm"
                />
            </div>

            <div className="ml-auto flex items-center gap-3">
                {!isOnline && (
                    <Badge variant="warning" className="gap-1">
                        <WifiOff className="h-3 w-3" /> Offline
                    </Badge>
                )}

                {can('B1.1.create') && (
                    <Button
                        asChild
                        className="h-10 rounded-full bg-[#0d6b58] px-4 font-semibold hover:bg-[#0a5848]"
                    >
                        <Link href={url('patients/create')}>
                            <Plus className="h-4 w-4" /> Add patient
                        </Link>
                    </Button>
                )}

                <button
                    className="relative flex h-10 w-10 items-center justify-center rounded-full text-gray-500 transition-colors hover:bg-gray-100"
                    aria-label="Notifications"
                >
                    <Bell className="h-5 w-5" />
                    <span className="absolute right-2.5 top-2.5 h-2 w-2 rounded-full bg-red-500" />
                </button>

                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <button className="flex items-center gap-2 rounded-full py-1 pl-1 pr-2 transition-colors hover:bg-gray-100">
                            <span className="flex h-9 w-9 items-center justify-center rounded-full bg-[#0d6b58] text-sm font-semibold text-white">
                                {initials(user?.name || 'U')}
                            </span>
                            <span className="hidden text-sm font-medium text-gray-700 lg:block">
                                {user?.name}
                            </span>
                            <ChevronDown className="h-4 w-4 text-gray-400" />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="w-56">
                        <DropdownMenuLabel>
                            <p className="font-semibold">{user?.name}</p>
                            <p className="text-xs font-normal text-muted-foreground">{user?.email}</p>
                        </DropdownMenuLabel>
                        {tenant?.branch && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuLabel className="flex items-center gap-2 text-xs font-normal text-muted-foreground">
                                    <Building2 className="h-3.5 w-3.5" />
                                    {tenant.company?.name} / {tenant.branch.name}
                                </DropdownMenuLabel>
                            </>
                        )}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link href={url('profile')}>Profile</Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')}
                        >
                            {theme === 'dark' ? <Sun className="h-4 w-4" /> : <Moon className="h-4 w-4" />}
                            {theme === 'dark' ? 'Light mode' : 'Dark mode'}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link href={url('logout')} method="post" as="button" className="w-full">
                                <LogOut className="h-4 w-4" /> Log out
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </header>
    );
}
