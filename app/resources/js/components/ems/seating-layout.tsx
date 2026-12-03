import ConfigLayout from '@/components/ems/config-layout';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { type FormEvent, type ReactNode } from 'react';

export type SeatingTab = 'venues' | 'zones' | 'seats' | 'gate-assignments';

const TABS: { key: SeatingTab; label: string; hint: string }[] = [
    { key: 'venues', label: 'Venues', hint: 'Places and their approved capacity' },
    { key: 'zones', label: 'Zones', hint: 'Seating sections: numbered seats or free seating' },
    { key: 'seats', label: 'Seats', hint: 'The numbered seats of each zone' },
    { key: 'gate-assignments', label: 'Gate assignment', hint: "Gates from the gate list, assigned to this venue's zones" },
];

/**
 * Configuration -> Venues & seating: one module, four submodules. Each submodule is a list with an Add button
 * and Edit / Delete on every row; Add and Edit open a side panel. The chosen venue is kept between tabs.
 */
export default function SeatingLayout({
    tab,
    venueId,
    toolbar,
    onAdd,
    addLabel,
    children,
}: {
    tab: SeatingTab;
    venueId?: string | null;
    toolbar?: ReactNode;
    onAdd?: () => void;
    addLabel?: string;
    children: ReactNode;
}) {
    return (
        <ConfigLayout
            title="Venues & seating"
            description="Everything about where people sit and enter, in one place. Every event at a venue uses its zones, seats and gates automatically; each event only decides seats for itself, walk-ins and which gates are on (its Seating tab). The gates themselves are listed in Configuration → Gates."
        >
            <nav className="flex flex-wrap gap-2" aria-label="Venues & seating">
                {TABS.map((t, i) => (
                    <Link
                        key={t.key}
                        href={`/config/${t.key}${venueId && t.key !== 'venues' ? `?venue=${venueId}` : ''}`}
                        className={cn(
                            'flex items-center gap-2 rounded-lg border px-3 py-2 text-sm',
                            tab === t.key ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-accent',
                        )}
                        title={t.hint}
                    >
                        <span
                            className={cn('flex size-5 items-center justify-center rounded-full text-xs', tab === t.key ? 'bg-white/20' : 'bg-muted')}
                        >
                            {i + 1}
                        </span>
                        {t.label}
                    </Link>
                ))}
            </nav>
            {(toolbar || onAdd) && (
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div className="flex flex-wrap items-end gap-3">{toolbar}</div>
                    {onAdd && <Button onClick={onAdd}>+ {addLabel ?? 'Add'}</Button>}
                </div>
            )}
            {children}
        </ConfigLayout>
    );
}

/** The Add / Edit form, in a panel that slides in from the right. */
export function SidePanel({
    open,
    onClose,
    title,
    description,
    onSubmit,
    submitLabel,
    processing,
    children,
    danger,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: ReactNode;
    onSubmit: (e: FormEvent) => void;
    submitLabel: string;
    processing?: boolean;
    children: ReactNode;
    danger?: ReactNode;
}) {
    return (
        <Sheet open={open} onOpenChange={(o) => !o && onClose()}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                <SheetHeader className="p-4 pb-0">
                    <SheetTitle>{title}</SheetTitle>
                    {description && <SheetDescription>{description}</SheetDescription>}
                </SheetHeader>
                <form
                    className="flex flex-col gap-4 p-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        onSubmit(e);
                    }}
                >
                    {children}
                    <div className="flex gap-2 pt-2">
                        <Button disabled={processing}>{submitLabel}</Button>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            Cancel
                        </Button>
                    </div>
                    {danger}
                </form>
            </SheetContent>
        </Sheet>
    );
}

/** Edit / Delete buttons at the end of a row. */
/**
 * Edit / Delete as icon buttons (pencil, trash) for list rows. The label shows on hover and is read by screen readers.
 * Pass only the actions a row supports; editLabel / deleteLabel rename them (e.g. "Revoke", "End").
 */
export function RowActions({
    onEdit,
    onDelete,
    editLabel = 'Edit',
    deleteLabel = 'Delete',
    deleteTitle,
    children,
}: {
    /** extra icon buttons, shown before Edit */
    children?: ReactNode;
    onEdit?: () => void;
    onDelete?: () => void;
    editLabel?: string;
    deleteLabel?: string;
    deleteTitle?: string;
}) {
    return (
        <div className="flex justify-end gap-1 whitespace-nowrap">
            {children}
            {onEdit && (
                <Button size="icon" variant="ghost" className="size-8" onClick={onEdit} title={editLabel} aria-label={editLabel}>
                    <Pencil className="size-4" />
                </Button>
            )}
            {onDelete && (
                <Button
                    size="icon"
                    variant="ghost"
                    className="size-8 text-red-600 hover:bg-red-50 hover:text-red-700 dark:hover:bg-red-950"
                    onClick={onDelete}
                    title={deleteTitle ?? deleteLabel}
                    aria-label={deleteLabel}
                >
                    <Trash2 className="size-4" />
                </Button>
            )}
        </div>
    );
}

/** Numbered seats / Free seating label. */
export function SeatingBadge({ mode }: { mode: 'numbered' | 'free' }) {
    return (
        <span
            className={cn(
                'rounded-full px-2 py-0.5 text-xs font-medium',
                mode === 'numbered' ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground',
            )}
        >
            {mode === 'numbered' ? 'Numbered seats' : 'Free seating'}
        </span>
    );
}
