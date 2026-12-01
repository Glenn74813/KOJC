import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';

interface FieldProps {
    label: string;
    id: string;
    error?: string;
    hint?: ReactNode;
    className?: string;
    children?: ReactNode;
    type?: string;
    value?: string | number | null;
    onChange?: (v: string) => void;
    required?: boolean;
    placeholder?: string;
    min?: number;
    max?: number;
}

/** Label + input (or custom children) + validation error. */
export function Field({ label, id, error, hint, className, children, type = 'text', value, onChange, required, placeholder, min, max }: FieldProps) {
    return (
        <div className={cn('grid gap-1.5', className)}>
            <Label htmlFor={id}>
                {label}
                {required && <span className="text-red-600"> *</span>}
            </Label>
            {children ?? (
                <Input
                    id={id}
                    type={type}
                    value={value ?? ''}
                    required={required}
                    placeholder={placeholder}
                    min={min}
                    max={max}
                    onChange={(e) => onChange?.(e.target.value)}
                />
            )}
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
            <InputError message={error} />
        </div>
    );
}

export function NativeSelect({
    id,
    value,
    onChange,
    options,
    placeholder,
    className,
    disabled,
}: {
    id: string;
    value: string | null | undefined;
    onChange: (v: string) => void;
    options: { value: string; label: string }[];
    placeholder?: string;
    className?: string;
    disabled?: boolean;
}) {
    return (
        <select
            id={id}
            disabled={disabled}
            value={value ?? ''}
            onChange={(e) => onChange(e.target.value)}
            className={cn(
                'border-input bg-background ring-offset-background focus-visible:ring-ring flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-xs focus-visible:ring-2 focus-visible:outline-none disabled:opacity-50',
                className,
            )}
        >
            {placeholder !== undefined && <option value="">{placeholder}</option>}
            {options.map((o) => (
                <option key={o.value} value={o.value}>
                    {o.label}
                </option>
            ))}
        </select>
    );
}

export function CheckboxField({
    id,
    label,
    checked,
    onChange,
    hint,
}: {
    id: string;
    label: string;
    checked: boolean;
    onChange: (v: boolean) => void;
    hint?: string;
}) {
    return (
        <label htmlFor={id} className="flex items-start gap-2 text-sm">
            <input id={id} type="checkbox" className="mt-0.5 size-4" checked={checked} onChange={(e) => onChange(e.target.checked)} />
            <span>
                {label}
                {hint && <span className="text-muted-foreground block text-xs">{hint}</span>}
            </span>
        </label>
    );
}
