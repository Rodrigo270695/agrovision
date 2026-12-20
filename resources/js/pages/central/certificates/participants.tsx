import { Head, Link, router } from '@inertiajs/react';
import {
    Award,
    ChevronDown,
    FileDown,
    FileSpreadsheet,
    History,
    Trash2,
    Upload,
    Users,
} from 'lucide-react';
import { useCallback, useState } from 'react';
import { DataToolbar } from '@/components/data-page/data-toolbar';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

type Training = {
    id: number;
    name: string;
    participants_count: number;
    certificates_count: number;
};

type IssuedCertificate = {
    id: number;
    code: string;
    token: string;
    course_title: string;
    issued_on: string | null;
    expires_on: string | null;
    template_name: string | null;
};

type Participant = {
    id: number;
    dni: string;
    full_name: string;
    certificates: IssuedCertificate[];
};

type HistoryRow = {
    id: number;
    code: string;
    token: string;
    participant_name: string;
    participant_dni: string;
    course_title: string;
    issued_on: string | null;
    expires_on: string | null;
    training_name: string | null;
    template_name: string | null;
};

type HistoryPage = {
    data: HistoryRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
};

type Filters = {
    tab: 'lote' | 'historial';
    q: string;
    capacitacion: number | null;
    lote: number | null;
};

type Props = {
    trainings: Training[];
    selected: number | null;
    participants: Participant[];
    history: HistoryPage;
    stats: {
        trainings: number;
        participants_in_lote: number;
        certificates_total: number;
    };
    filters: Filters;
};

const TONES = [
    { bar: 'bg-[#12355b]', soft: 'bg-[#e7eef6]', text: 'text-[#12355b]', chip: 'bg-[#12355b]' },
    { bar: 'bg-[#0f766e]', soft: 'bg-[#e6f6f3]', text: 'text-[#0f766e]', chip: 'bg-[#0f766e]' },
    { bar: 'bg-[#1d4ed8]', soft: 'bg-[#e8efff]', text: 'text-[#1d4ed8]', chip: 'bg-[#1d4ed8]' },
    { bar: 'bg-[#a16207]', soft: 'bg-[#fbf3e4]', text: 'text-[#a16207]', chip: 'bg-[#a16207]' },
    { bar: 'bg-[#9f1239]', soft: 'bg-[#fde8ee]', text: 'text-[#9f1239]', chip: 'bg-[#9f1239]' },
];

function tone(index: number) {
    return TONES[index % TONES.length];
}

function initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);

    return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase() || '•';
}

function historyExportUrl(q: string, lote: number | null): string {
    const params = new URLSearchParams();

    if (q.trim() !== '') {
        params.set('q', q.trim());
    }

    if (lote) {
        params.set('lote', String(lote));
    }

    const query = params.toString();

    return `/plataforma/certificados/participantes/historial/excel${query ? `?${query}` : ''}`;
}

export default function CentralParticipants({
    trainings,
    selected,
    participants,
    history,
    stats,
    filters,
}: Props) {
    const [name, setName] = useState('');
    const [dnis, setDnis] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [importOpen, setImportOpen] = useState(participants.length === 0);

    const current = trainings.find((training) => training.id === selected) ?? null;
    const currentIndex = Math.max(
        0,
        trainings.findIndex((training) => training.id === selected),
    );
    const currentTone = tone(currentIndex);

    const navigate = useCallback(
        (patch: Partial<Filters> & { page?: number }) => {
            const tab = patch.tab ?? filters.tab;
            const q = patch.q !== undefined ? patch.q : (filters.q ?? '');
            const params: Record<string, string | number> = { tab, q };

            const capacitacion = patch.capacitacion ?? selected;
            if (capacitacion) {
                params.capacitacion = capacitacion;
            }

            if (tab === 'historial') {
                const lote = 'lote' in patch ? patch.lote : filters.lote;
                if (lote) {
                    params.lote = lote;
                }
            }

            if (patch.page) {
                params.page = patch.page;
            }

            router.get('/plataforma/certificados/participantes', params, {
                preserveState: true,
                preserveScroll: true,
            });
        },
        [filters.lote, filters.q, filters.tab, selected],
    );

    const selectTraining = (id: number) => {
        navigate({ capacitacion: id, tab: 'lote' });
    };

    const createTraining = () => {
        if (name.trim() === '') {
            return;
        }

        router.post(
            '/plataforma/certificados/capacitaciones',
            { name },
            {
                onSuccess: () => setName(''),
            },
        );
    };

    const importBatch = () => {
        if (!current) {
            return;
        }

        router.post(
            `/plataforma/certificados/capacitaciones/${current.id}/participantes`,
            { dnis, file },
            {
                forceFormData: true,
                onSuccess: () => {
                    setDnis('');
                    setFile(null);
                },
            },
        );
    };

    return (
        <>
            <Head title="Participantes" />
            <div className="flex min-h-0 flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-xs font-semibold tracking-[0.2em] text-[#0f766e] uppercase">
                            Certificado
                        </p>
                        <h1 className="text-2xl font-semibold tracking-tight text-[#12355b] md:text-3xl">
                            Participantes
                        </h1>
                        <p className="mt-2 max-w-2xl text-sm leading-relaxed text-muted-foreground">
                            El lote actual sirve para cargar DNI y emitir certificados. Los
                            emitidos quedan en el historial: no se pierden al agregar
                            participantes nuevos.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Stat
                            label="Capacitaciones"
                            value={stats.trainings}
                            className="bg-[#e7eef6] text-[#12355b]"
                        />
                        <Stat
                            label="En este lote"
                            value={stats.participants_in_lote}
                            className="bg-[#e6f6f3] text-[#0f766e]"
                        />
                        <Stat
                            label="Certificados emitidos"
                            value={stats.certificates_total}
                            className="bg-[#f0f4ff] text-[#1d4ed8]"
                        />
                    </div>
                </header>

                <div className="grid min-h-0 items-stretch gap-5 xl:grid-cols-[minmax(280px,320px)_minmax(0,1fr)] xl:max-h-[calc(100vh-11rem)]">
                    <aside className="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-[#d8e3ef] bg-white shadow-sm">
                        <div className="shrink-0 border-b border-[#e6eef6] bg-[#f7fafc] px-4 py-3">
                            <h2 className="text-sm font-semibold text-[#12355b]">
                                Capacitaciones
                            </h2>
                        </div>
                        <div className="shrink-0 space-y-2 border-b border-[#e6eef6] p-4">
                            <Label htmlFor="training-name" className="text-[#12355b]">
                                Nueva capacitación
                            </Label>
                            <Input
                                id="training-name"
                                value={name}
                                onChange={(event) => setName(event.target.value)}
                                placeholder="Trabajos en altura"
                                className="border-[#d8e3ef]"
                            />
                            <Button type="button" onClick={createTraining} className="w-full">
                                Crear lote
                            </Button>
                        </div>
                        <ul className="min-h-0 flex-1 space-y-2 overflow-y-auto p-4 pt-3">
                            {trainings.map((training, index) => {
                                const paint = tone(index);
                                const active =
                                    training.id === selected && filters.tab === 'lote';

                                return (
                                    <li key={training.id}>
                                        <button
                                            type="button"
                                            onClick={() => selectTraining(training.id)}
                                            className={cn(
                                                'flex w-full cursor-pointer items-start gap-3 rounded-xl border px-3 py-2.5 text-left transition',
                                                active
                                                    ? cn('border-transparent shadow-sm', paint.soft)
                                                    : 'border-[#e6eef6] bg-white hover:bg-[#f7fafc]',
                                            )}
                                        >
                                            <span
                                                className={cn(
                                                    'mt-1 h-9 w-1.5 shrink-0 rounded-full',
                                                    paint.bar,
                                                )}
                                            />
                                            <span className="min-w-0 flex-1">
                                                <span
                                                    className={cn(
                                                        'block text-sm leading-snug font-medium wrap-break-word',
                                                        paint.text,
                                                    )}
                                                >
                                                    {training.name}
                                                </span>
                                                <span className="mt-1 block text-xs text-muted-foreground">
                                                    {training.participants_count} en lote ·{' '}
                                                    {training.certificates_count} certificados
                                                </span>
                                            </span>
                                        </button>
                                    </li>
                                );
                            })}
                            {trainings.length === 0 && (
                                <li className="rounded-xl bg-[#f7fafc] px-3 py-6 text-center text-sm text-muted-foreground">
                                    Crea la primera capacitación.
                                </li>
                            )}
                        </ul>
                    </aside>

                    <section className="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-[#d8e3ef] bg-white shadow-sm">
                        <div className="shrink-0 flex flex-col gap-3 border-b border-[#e6eef6] px-4 py-3 lg:flex-row lg:items-center">
                            <div className="flex flex-wrap gap-2">
                                <TabButton
                                    active={filters.tab === 'lote'}
                                    onClick={() => navigate({ tab: 'lote' })}
                                    icon={Users}
                                >
                                    Lote actual
                                </TabButton>
                                <TabButton
                                    active={filters.tab === 'historial'}
                                    onClick={() => navigate({ tab: 'historial' })}
                                    icon={History}
                                >
                                    Historial emitidos
                                </TabButton>
                            </div>
                            <DataToolbar
                                search={filters.q ?? ''}
                                onSearchChange={(q) => navigate({ q })}
                                placeholder="Buscar nombre, DNI, curso o código…"
                                className="min-w-0 flex-1 lg:justify-end"
                                searchWrapperClassName="w-full sm:max-w-none lg:max-w-xl"
                            />
                        </div>

                        {filters.tab === 'historial' ? (
                            <HistoryPanel
                                history={history}
                                trainings={trainings}
                                filterLote={filters.lote}
                                searchQuery={filters.q ?? ''}
                                exportHref={historyExportUrl(filters.q ?? '', filters.lote)}
                                onFilterLote={(id) =>
                                    navigate({ tab: 'historial', lote: id })
                                }
                            />
                        ) : current ? (
                            <LotePanel
                                current={current}
                                currentTone={currentTone}
                                participants={participants}
                                importOpen={importOpen}
                                setImportOpen={setImportOpen}
                                dnis={dnis}
                                setDnis={setDnis}
                                file={file}
                                setFile={setFile}
                                importBatch={importBatch}
                            />
                        ) : (
                            <p className="px-5 py-10 text-sm text-muted-foreground">
                                Crea una capacitación para cargar participantes.
                            </p>
                        )}
                    </section>
                </div>
            </div>
        </>
    );
}

function TabButton({
    active,
    onClick,
    icon: Icon,
    children,
}: {
    active: boolean;
    onClick: () => void;
    icon: typeof Users;
    children: React.ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={cn(
                'inline-flex cursor-pointer items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium transition',
                active
                    ? 'bg-[#12355b] text-white shadow-sm'
                    : 'text-[#12355b] hover:bg-[#e7eef6]',
            )}
        >
            <Icon className="size-3.5" />
            {children}
        </button>
    );
}

function LotePanel({
    current,
    currentTone,
    participants,
    importOpen,
    setImportOpen,
    dnis,
    setDnis,
    file,
    setFile,
    importBatch,
}: {
    current: Training;
    currentTone: (typeof TONES)[0];
    participants: Participant[];
    importOpen: boolean;
    setImportOpen: (open: boolean) => void;
    dnis: string;
    setDnis: (value: string) => void;
    file: File | null;
    setFile: (file: File | null) => void;
    importBatch: () => void;
}) {
    return (
        <div className="flex min-h-0 flex-1 flex-col overflow-hidden">
            <div
                className={cn(
                    'flex shrink-0 items-start justify-between gap-3 px-5 py-4',
                    currentTone.soft,
                )}
            >
                <div>
                    <p
                        className={cn(
                            'text-xs font-semibold tracking-wide uppercase',
                            currentTone.text,
                        )}
                    >
                        Lote activo
                    </p>
                    <h2 className="text-xl font-semibold text-[#12355b]">{current.name}</h2>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    className="shrink-0 bg-white"
                    disabled={current.certificates_count > 0}
                    title={
                        current.certificates_count > 0
                            ? 'Hay certificados emitidos; usa el historial.'
                            : undefined
                    }
                    onClick={() => {
                        if (
                            confirm(
                                `¿Eliminar la capacitación “${current.name}” y sus participantes del lote?`,
                            )
                        ) {
                            router.delete(
                                `/plataforma/certificados/capacitaciones/${current.id}`,
                            );
                        }
                    }}
                >
                    Eliminar lote
                </Button>
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto p-4">
                <Collapsible
                    open={importOpen}
                    onOpenChange={setImportOpen}
                    className="rounded-xl border border-[#d8e3ef]"
                >
                    <CollapsibleTrigger className="flex w-full cursor-pointer items-center justify-between px-4 py-3 text-left">
                        <span>
                            <span className="block text-sm font-semibold text-[#12355b]">
                                Agregar DNI al lote
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                API Perú completa el nombre. Máximo 40 por envío.
                            </span>
                        </span>
                        <ChevronDown
                            className={cn(
                                'size-4 text-muted-foreground transition',
                                importOpen && 'rotate-180',
                            )}
                        />
                    </CollapsibleTrigger>
                    <CollapsibleContent className="grid gap-3 border-t border-[#e6eef6] px-4 py-4">
                        <Label htmlFor="dnis">DNI, uno por línea o separados por coma</Label>
                        <textarea
                            id="dnis"
                            value={dnis}
                            onChange={(event) => setDnis(event.target.value)}
                            rows={5}
                            className="rounded-lg border border-[#d8e3ef] px-3 py-2 text-sm text-[#12355b]"
                            placeholder={'45652349\n12345678'}
                        />
                        <label className="flex cursor-pointer items-center gap-3 rounded-xl border border-dashed border-[#d8e3ef] bg-background px-3 py-2">
                            <span className="grid h-10 w-10 place-items-center rounded-lg bg-[#e7eef6] text-[#12355b]">
                                <Upload className="size-4" />
                            </span>
                            <span className="min-w-0">
                                <span className="block text-sm font-medium text-[#12355b]">
                                    Archivo .txt o .csv
                                </span>
                                <span className="block truncate text-xs text-muted-foreground">
                                    {file?.name ?? 'Ningún archivo elegido'}
                                </span>
                            </span>
                            <input
                                type="file"
                                accept=".txt,.csv,text/plain"
                                className="sr-only"
                                onChange={(event) => setFile(event.target.files?.[0] ?? null)}
                            />
                        </label>
                        <Button
                            type="button"
                            onClick={importBatch}
                            className="bg-[#0f766e] hover:bg-[#0d655e]"
                        >
                            Consultar y agregar
                        </Button>
                    </CollapsibleContent>
                </Collapsible>

                <ul className="mt-4 grid gap-2">
                    {participants.map((person, index) => {
                        const paint = tone(index);
                        const latest = person.certificates[0];

                        return (
                            <li
                                key={person.id}
                                className="rounded-xl border border-[#e6eef6] px-3 py-2.5"
                            >
                                <div className="flex items-center gap-3">
                                    <span
                                        className={cn(
                                            'grid h-10 w-10 shrink-0 place-items-center rounded-full text-xs font-semibold text-white',
                                            paint.chip,
                                        )}
                                    >
                                        {initials(person.full_name)}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium text-[#12355b]">
                                            {person.full_name}
                                        </span>
                                        <span className={cn('text-xs font-medium', paint.text)}>
                                            DNI {person.dni}
                                        </span>
                                    </span>
                                    {latest ? (
                                        <a
                                            href={`/validar-certificado/${latest.token}/pdf`}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-[#e6f6f3] px-2 py-1 text-xs font-medium text-[#0f766e] hover:underline"
                                        >
                                            <FileDown className="size-3" />
                                            PDF
                                        </a>
                                    ) : (
                                        <span className="shrink-0 text-xs text-muted-foreground">
                                            Sin emitir
                                        </span>
                                    )}
                                    <button
                                        type="button"
                                        aria-label="Eliminar participante"
                                        disabled={person.certificates.length > 0}
                                        className="cursor-pointer rounded-lg p-2 text-muted-foreground hover:bg-[#fde8ee] hover:text-[#9f1239] disabled:cursor-not-allowed disabled:opacity-40"
                                        onClick={() =>
                                            router.delete(
                                                `/plataforma/certificados/participantes/${person.id}`,
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </button>
                                </div>
                                {person.certificates.length > 0 ? (
                                    <div className="mt-2 flex flex-wrap gap-1.5 ps-[52px]">
                                        {person.certificates.map((cert) => (
                                            <span
                                                key={cert.id}
                                                className="inline-flex items-center gap-1 rounded-full bg-[#f0f4ff] px-2 py-0.5 text-[11px] font-medium text-[#1d4ed8]"
                                            >
                                                <Award className="size-3" />
                                                {cert.code} · {cert.issued_on}
                                            </span>
                                        ))}
                                    </div>
                                ) : null}
                            </li>
                        );
                    })}
                    {participants.length === 0 && (
                        <li className="flex flex-col items-center gap-2 rounded-xl bg-[#f7fafc] px-4 py-10 text-center">
                            <Users className="size-6 text-[#0f766e]" />
                            <p className="text-sm text-muted-foreground">
                                Este lote todavía no tiene participantes.
                            </p>
                        </li>
                    )}
                </ul>
            </div>
        </div>
    );
}

function HistoryPanel({
    history,
    trainings,
    filterLote,
    searchQuery,
    exportHref,
    onFilterLote,
}: {
    history: HistoryPage;
    trainings: Training[];
    filterLote: number | null;
    searchQuery: string;
    exportHref: string;
    onFilterLote: (id: number | null) => void;
}) {
    return (
        <div className="flex min-h-0 flex-1 flex-col overflow-hidden">
            <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-[#e6eef6] px-4 py-3">
                <Label htmlFor="filter-lote" className="sr-only">
                    Filtrar por capacitación
                </Label>
                <select
                    id="filter-lote"
                    value={filterLote ?? ''}
                    onChange={(event) => {
                        const value = event.target.value;
                        onFilterLote(value ? Number(value) : null);
                    }}
                    className="rounded-lg border border-[#d8e3ef] bg-white px-3 py-2 text-sm text-[#12355b]"
                >
                    <option value="">Todas las capacitaciones</option>
                    {trainings.map((training) => (
                        <option key={training.id} value={training.id}>
                            {training.name}
                        </option>
                    ))}
                </select>
                <span className="text-xs text-muted-foreground">
                    {history.total} certificado{history.total === 1 ? '' : 's'}
                    {searchQuery.trim() !== '' ? ' (filtrados)' : ''}
                </span>
                <Button
                    asChild
                    variant="outline"
                    size="sm"
                    className="ms-auto border-[#d8e3ef] bg-white"
                >
                    <a href={exportHref} download>
                        <FileSpreadsheet className="size-4" />
                        Excel
                    </a>
                </Button>
            </div>

            <div className="min-h-0 flex-1 overflow-auto">
                <table className="w-full min-w-[640px] text-left text-sm">
                    <thead className="sticky top-0 bg-[#f7fafc] text-xs font-semibold tracking-wide text-[#12355b] uppercase">
                        <tr>
                            <th className="px-4 py-3">Participante</th>
                            <th className="px-4 py-3">Capacitación</th>
                            <th className="px-4 py-3">Curso</th>
                            <th className="px-4 py-3">Emitido</th>
                            <th className="px-4 py-3 text-right">PDF</th>
                        </tr>
                    </thead>
                    <tbody>
                        {history.data.map((row) => (
                            <tr key={row.id} className="border-t border-[#e6eef6]">
                                <td className="px-4 py-3">
                                    <span className="block font-medium text-[#12355b]">
                                        {row.participant_name}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        DNI {row.participant_dni}
                                    </span>
                                </td>
                                <td className="max-w-[180px] px-4 py-3 text-muted-foreground">
                                    <span className="line-clamp-2">{row.training_name ?? '—'}</span>
                                </td>
                                <td className="px-4 py-3">
                                    <span className="block text-[#12355b]">{row.course_title}</span>
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {row.code}
                                    </span>
                                </td>
                                <td className="px-4 py-3 text-muted-foreground">
                                    {row.issued_on ?? '—'}
                                    {row.expires_on ? (
                                        <span className="block text-xs">Vence {row.expires_on}</span>
                                    ) : null}
                                </td>
                                <td className="px-4 py-3 text-right">
                                    <a
                                        href={`/validar-certificado/${row.token}/pdf`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex items-center gap-1 text-sm font-medium text-[#0f766e] hover:underline"
                                    >
                                        <FileDown className="size-3.5" />
                                        Descargar
                                    </a>
                                </td>
                            </tr>
                        ))}
                        {history.data.length === 0 && (
                            <tr>
                                <td
                                    colSpan={5}
                                    className="px-4 py-12 text-center text-sm text-muted-foreground"
                                >
                                    No hay certificados con esos filtros.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            {history.last_page > 1 ? (
                <div className="flex shrink-0 flex-wrap gap-1 border-t border-[#e6eef6] px-4 py-3">
                    {history.links.map((link, index) =>
                        link.url ? (
                            <Link
                                key={`${link.label}-${index}`}
                                href={link.url}
                                preserveScroll
                                preserveState
                                className={cn(
                                    'rounded-lg px-2.5 py-1 text-xs font-medium',
                                    link.active
                                        ? 'bg-[#12355b] text-white'
                                        : 'text-[#12355b] hover:bg-[#e7eef6]',
                                )}
                            >
                                <span dangerouslySetInnerHTML={{ __html: link.label }} />
                            </Link>
                        ) : null,
                    )}
                </div>
            ) : null}
        </div>
    );
}

function Stat({
    label,
    value,
    className,
}: {
    label: string;
    value: number;
    className: string;
}) {
    return (
        <div className={cn('rounded-xl px-4 py-2', className)}>
            <p className="text-xs font-medium opacity-80">{label}</p>
            <p className="text-lg font-semibold tabular-nums">{value}</p>
        </div>
    );
}

CentralParticipants.layout = {
    breadcrumbs: [
        { title: 'Panel', href: '/plataforma' },
        { title: 'Certificado', href: '/plataforma/certificados/participantes' },
        { title: 'Participantes', href: '/plataforma/certificados/participantes' },
    ],
};