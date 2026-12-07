import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useCan } from '@/lib/ems';
import { type NavItem } from '@/types';
import { Link } from '@inertiajs/react';
import {
    Armchair,
    CalendarDays,
    ClipboardList,
    DoorOpen,
    LayoutGrid,
    LogIn,
    RefreshCw,
    ScrollText,
    Settings2,
    ShieldCheck,
    Smartphone,
    Users,
} from 'lucide-react';
import AppLogo from './app-logo';

export function AppSidebar() {
    const can = useCan();
    const items: (NavItem & { show: boolean })[] = [
        { title: 'Dashboard', url: '/dashboard', icon: LayoutGrid, show: true },
        { title: 'Events', url: '/events', icon: CalendarDays, show: can('events.view') },
        { title: 'Audit log', url: '/audit', icon: ScrollText, show: can('audit.view') },
        { title: 'Sign-ins', url: '/sign-ins', icon: LogIn, show: can('audit.view') },
    ];
    // Configuration module: everything system-wide.
    const config: (NavItem & { show: boolean })[] = [
        {
            title: 'Venues & seating',
            url: '/config/venues',
            icon: Armchair,
            show: can('events.manage'),
            match: ['/config/zones', '/config/seats', '/config/gate-assignments'],
        },
        { title: 'Gates', url: '/config/gates', icon: DoorOpen, show: can('gates.manage') },
        { title: 'Registration forms', url: '/config/forms', icon: ClipboardList, show: can('events.manage') },
        { title: 'Devices', url: '/config/devices', icon: Smartphone, show: can('devices.view') },
        { title: 'Users', url: '/config/users', icon: Users, show: can('users.manage') },
        { title: 'Roles & permissions', url: '/config/roles', icon: ShieldCheck, show: can('users.manage') },
        { title: 'System settings', url: '/config/settings', icon: Settings2, show: can('settings.manage') },
        { title: 'Sync', url: '/config/sync', icon: RefreshCw, show: can('sync.manage') },
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/dashboard" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>
            <SidebarContent>
                <NavMain items={items.filter((i) => i.show)} />
                {config.some((i) => i.show) && <NavMain label="Configuration" items={config.filter((i) => i.show)} />}
            </SidebarContent>
            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
