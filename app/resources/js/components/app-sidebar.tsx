import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useCan } from '@/lib/ems';
import { type NavItem } from '@/types';
import { Link } from '@inertiajs/react';
import { Building2, CalendarDays, LayoutGrid, RefreshCw, ScrollText, Users } from 'lucide-react';
import AppLogo from './app-logo';

export function AppSidebar() {
    const can = useCan();
    const items: (NavItem & { show: boolean })[] = [
        { title: 'Dashboard', url: '/dashboard', icon: LayoutGrid, show: true },
        { title: 'Events', url: '/events', icon: CalendarDays, show: can('events.view') },
        { title: 'Venues', url: '/venues', icon: Building2, show: can('events.manage') },
        { title: 'Users & roles', url: '/users', icon: Users, show: can('users.manage') },
        { title: 'Sync', url: '/sync', icon: RefreshCw, show: can('sync.manage') },
        { title: 'Audit log', url: '/audit', icon: ScrollText, show: can('audit.view') },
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
            </SidebarContent>
            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
