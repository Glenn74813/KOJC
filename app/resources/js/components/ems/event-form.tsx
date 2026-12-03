import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { fromLocalInput, toLocalInput } from '@/lib/ems';
import { type InertiaFormProps } from '@inertiajs/react';

export interface EventFormData {
    venue_id: string;
    name: string;
    slug: string;
    description: string;
    starts_at: string;
    ends_at: string;
    status: string;
    approved_capacity: number;
    registration_opens_at: string;
    registration_closes_at: string;
    reentry_policy: string;
    duplicate_window_seconds: number;
    device_lease_hours: number;
    capacity_override: boolean;
    capacity_override_reason: string;
    [key: string]: string | number | boolean;
}

export function emptyEvent(venueId: string, capacity: number): EventFormData {
    return {
        venue_id: venueId,
        name: '',
        slug: '',
        description: '',
        starts_at: '',
        ends_at: '',
        status: 'draft',
        approved_capacity: capacity,
        registration_opens_at: '',
        registration_closes_at: '',
        reentry_policy: 'none',
        duplicate_window_seconds: 10,
        device_lease_hours: 12,
        capacity_override: false,
        capacity_override_reason: '',
    };
}

/** Existing event (UTC ISO from the server) -> form values in Manila time. */
export function eventToForm(e: Record<string, unknown>, tz: string): EventFormData {
    return {
        ...emptyEvent(String(e.venue_id), Number(e.approved_capacity)),
        name: String(e.name ?? ''),
        slug: String(e.slug ?? ''),
        description: String(e.description ?? ''),
        status: String(e.status),
        starts_at: toLocalInput(e.starts_at as string, tz),
        ends_at: toLocalInput(e.ends_at as string, tz),
        registration_opens_at: toLocalInput(e.registration_opens_at as string, tz),
        registration_closes_at: toLocalInput(e.registration_closes_at as string, tz),
        reentry_policy: String(e.reentry_policy),
        duplicate_window_seconds: Number(e.duplicate_window_seconds),
        device_lease_hours: Number(e.device_lease_hours),
        capacity_override: Boolean(e.capacity_override),
        capacity_override_reason: String(e.capacity_override_reason ?? ''),
    };
}

/** The times were shown in `tz` (eventToForm), so they are read back in `tz`. */
export function eventPayload(d: EventFormData, tz = 'Asia/Manila') {
    return {
        ...d,
        starts_at: fromLocalInput(d.starts_at, tz),
        ends_at: fromLocalInput(d.ends_at, tz),
        registration_opens_at: fromLocalInput(d.registration_opens_at, tz),
        registration_closes_at: fromLocalInput(d.registration_closes_at, tz),
    };
}

export function EventFormFields({
    form,
    venues,
    statuses,
    policies,
    autoSlug = false,
}: {
    form: InertiaFormProps<EventFormData>;
    venues: { id: string; name: string }[];
    statuses: string[];
    policies: string[];
    autoSlug?: boolean;
}) {
    const { data, setData, errors } = form;
    return (
        <>
            <Field
                label="Name"
                id="name"
                required
                value={data.name}
                error={errors.name}
                onChange={(v) =>
                    setData((d) => ({
                        ...d,
                        name: v,
                        slug: autoSlug
                            ? v
                                  .toLowerCase()
                                  .replace(/[^a-z0-9]+/g, '-')
                                  .replace(/^-|-$/g, '')
                            : d.slug,
                    }))
                }
            />
            <Field
                label="URL slug"
                id="slug"
                required
                value={data.slug}
                error={errors.slug}
                onChange={(v) => setData('slug', v)}
                hint="Public registration link is /e/<slug>"
            />
            <Field label="Venue" id="venue_id" error={errors.venue_id}>
                <NativeSelect
                    id="venue_id"
                    value={data.venue_id}
                    onChange={(v) => setData('venue_id', v)}
                    options={venues.map((v) => ({ value: v.id, label: v.name }))}
                />
            </Field>
            <Field label="Status" id="status" error={errors.status}>
                <NativeSelect
                    id="status"
                    value={data.status}
                    onChange={(v) => setData('status', v)}
                    options={statuses.map((s) => ({ value: s, label: s.replaceAll('_', ' ') }))}
                />
            </Field>
            <Field
                label="Starts (Manila time)"
                id="starts_at"
                type="datetime-local"
                required
                value={data.starts_at}
                error={errors.starts_at}
                onChange={(v) => setData('starts_at', v)}
            />
            <Field
                label="Ends (Manila time)"
                id="ends_at"
                type="datetime-local"
                required
                value={data.ends_at}
                error={errors.ends_at}
                onChange={(v) => setData('ends_at', v)}
            />
            <Field
                label="Registration opens"
                id="registration_opens_at"
                type="datetime-local"
                value={data.registration_opens_at}
                error={errors.registration_opens_at}
                onChange={(v) => setData('registration_opens_at', v)}
            />
            <Field
                label="Registration closes (cutoff)"
                id="registration_closes_at"
                type="datetime-local"
                value={data.registration_closes_at}
                error={errors.registration_closes_at}
                onChange={(v) => setData('registration_closes_at', v)}
                hint="After the cutoff, export data to the on-site servers."
            />
            <Field
                label="Approved venue capacity"
                id="approved_capacity"
                type="number"
                required
                value={data.approved_capacity}
                error={errors.approved_capacity}
                onChange={(v) => setData('approved_capacity', Number(v))}
            />
            <Field
                label="Re-entry policy"
                id="reentry_policy"
                error={errors.reentry_policy}
                hint="exit scan required = attendee must scan out before re-entering"
            >
                <NativeSelect
                    id="reentry_policy"
                    value={data.reentry_policy}
                    onChange={(v) => setData('reentry_policy', v)}
                    options={policies.map((p) => ({ value: p, label: p.replaceAll('_', ' ') }))}
                />
            </Field>
            <Field
                label="Offline device lease (hours)"
                id="device_lease_hours"
                type="number"
                value={data.device_lease_hours}
                error={errors.device_lease_hours}
                onChange={(v) => setData('device_lease_hours', Number(v))}
                hint="A phone that cannot reconnect stops scanning after this long."
            />
            <Field
                label="Duplicate window (seconds)"
                id="duplicate_window_seconds"
                type="number"
                value={data.duplicate_window_seconds}
                error={errors.duplicate_window_seconds}
                onChange={(v) => setData('duplicate_window_seconds', Number(v))}
            />
            <div className="grid gap-2 md:col-span-2">
                <CheckboxField
                    id="capacity_override"
                    label="Authorize zone seats that do not add up to the approved capacity"
                    checked={data.capacity_override}
                    onChange={(v) => setData('capacity_override', v)}
                />
                {data.capacity_override && (
                    <Field
                        label="Override reason"
                        id="capacity_override_reason"
                        required
                        value={data.capacity_override_reason}
                        error={errors.capacity_override_reason}
                        onChange={(v) => setData('capacity_override_reason', v)}
                    />
                )}
            </div>
            <Field label="Description" id="description" className="md:col-span-2" error={errors.description}>
                <textarea
                    id="description"
                    className="border-input min-h-20 rounded-md border bg-transparent px-3 py-2 text-sm"
                    value={data.description}
                    onChange={(e) => setData('description', e.target.value)}
                />
            </Field>
        </>
    );
}
