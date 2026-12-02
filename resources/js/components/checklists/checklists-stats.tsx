import {
    FileText,
    ClipboardCheck,
    ClipboardList,
    LayoutGrid,
    CircleCheck,
    Clock,
} from 'lucide-react';
import { cn } from '@/lib/utils';

export type ChecklistsStatsData = {
    total: number;
    draft: number;
    pending?: number;
    completed: number;
    page: string;
    on_screen: number;
    last_inspection_on?: string | null;
    days_since_last_inspection?: number | null;
};

const items = [
    {
        key: 'total',
        label: 'Total',
        icon: ClipboardList,
        className: 'bg-brand-100 text-brand-500',
    },
    {
        key: 'draft',
        label: 'Borradores',
        icon: FileText,
        className: 'bg-[#fff1e6] text-[#c2410c]',
    },
    {
        key: 'pending',
        label: 'Pendientes',
        icon: Clock,
        className: 'bg-[#eef1f5] text-[#64748b]',
    },
    {
        key: 'completed',
        label: 'Completados',
        icon: CircleCheck,
        className: 'bg-[#e8f7ef] text-[#15803d]',
    },
    {
        key: 'page',
        label: 'Página',
        icon: ClipboardCheck,
        className: 'bg-[#efe8fb] text-[#6d28d9]',
    },
    {
        key: 'on_screen',
        label: 'En pantalla',
        icon: LayoutGrid,
        className: 'bg-[#eef1f5] text-[#64748b]',
    },
] as const;

type Props = {
    stats: ChecklistsStatsData;
};

export function ChecklistsStats({ stats }: Props) {
    return (
        <div className="flex flex-wrap gap-2">
            {items.map(({ key, label, icon: Icon, className }) => (
                <div
                    key={key}
                    className={cn(
                        'inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-xs font-medium',
                        className,
                    )}
                >
                    <Icon className="size-3.5 shrink-0" />
                    <span>
                        {label}{' '}
                        <strong className="font-semibold">
                            {stats[key] ?? '—'}
                        </strong>
                    </span>
                </div>
            ))}
        </div>
    );
}
