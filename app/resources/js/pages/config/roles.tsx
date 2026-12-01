import ConfigLayout from '@/components/ems/config-layout';
import { Section } from '@/components/ems/ui';

interface Props {
    permissions: string[];
    roles: { name: string; users: number; permissions: string[] }[];
}

/** Read-only matrix of what each role may do. Roles are assigned under Users. */
export default function Roles({ permissions, roles }: Props) {
    return (
        <ConfigLayout title="Roles & permissions" description="What each staff role can do. Give people roles on the Users tab.">
            <Section title="Permission matrix">
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="text-muted-foreground border-b text-left text-xs">
                                <th className="px-2 py-2 font-medium">Permission</th>
                                {roles.map((r) => (
                                    <th key={r.name} className="px-2 py-2 text-center font-medium whitespace-nowrap">
                                        {r.name}
                                        <div className="font-normal">{r.users} user(s)</div>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {permissions.map((p) => (
                                <tr key={p} className="border-b last:border-0">
                                    <td className="px-2 py-1.5 font-mono text-xs">{p}</td>
                                    {roles.map((r) => (
                                        <td key={r.name} className="px-2 py-1.5 text-center">
                                            {r.permissions.includes(p) ? (
                                                <span className="text-primary font-bold" aria-label="yes">
                                                    ✓
                                                </span>
                                            ) : (
                                                <span className="text-muted-foreground" aria-label="no">
                                                    ·
                                                </span>
                                            )}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Section>
        </ConfigLayout>
    );
}
