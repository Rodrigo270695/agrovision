import { Pencil, Shield, Trash2, UserCheck, Users } from 'lucide-react';
import { router, usePage } from '@inertiajs/react';
import { useCallback, useMemo } from 'react';
import {
    DataPagination,
    DataTable,
    DataToolbar,
    EmptyState,
    FilterChips,
    StatBadge,
    type DataTableColumn,
    type FilterChip,
    type SortState,
} from '@/components/data-page';
import { RowActionsMenu } from '@/components/shared/row-actions-menu';
import type { RoleOption } from '@/components/users/user-roles-modal';
import { useCan } from '@/hooks/use-can';
import { isBrowserOnline } from '@/lib/offline/ids';
import { asPaginated } from '@/lib/paginated';
import { toast } from 'sonner';
import type { Auth } from '@/types';

export type UserRoleRef = {
    id: number;
    name: string;
};

export type UserItem = {
    id: number | string;
    pending_sync?: boolean;
    is_active?: boolean;
    name: string;
    email: string;
    document_type?: string | null;
    document_number?: string | null;
    phone?: string | null;
    roles_count: number;
    roles?: UserRoleRef[];
    place_id?: number | null;
    place?: {
        id: number;
        name: string;
        site?: { id: number; name: string } | null;
    } | null;
    places?: {
        id: number;
        name: string;
        site?: { id: number; name: string } | null;
    }[];
    created_at?: string | null;
};

export type UsersPagination = {
    data: UserItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

export type UsersFilters = {
    search: string;
    role?: string | null;
    sort: 'name' | 'email' | 'roles_count' | 'created_at';
    direction: 'asc' | 'desc';
    per_page: number;
};

type Props = {
    users: UsersPagination;
    filters: UsersFilters;
    roleOptions?: RoleOption[];
    onEdit: (user: UserItem) => void;
    onDelete: (user: UserItem) => void;
    onAssignRoles: (user: UserItem) => void;
    onReactivate?: (user: UserItem) => void;
};

type RoleFilter = 'all' | 'none' | string;

type SortKey = UsersFilters['sort'];

function formatDate(value?: string | null): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    return date
        .toLocaleDateString('es-PE', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        })
        .replace('.', '');
}

function UserActions({
    user,
    currentUserId,
    onEdit,
    onDelete,
    onAssignRoles,
    onReactivate,
}: {
    user: UserItem;
    currentUserId?: number;
    onEdit: (user: UserItem) => void;
    onDelete: (user: UserItem) => void;
    onAssignRoles: (user: UserItem) => void;
    onReactivate?: (user: UserItem) => void;
}) {
    const { can } = useCan();
    const isSelf = currentUserId === user.id;
    const isActive = user.is_active !== false;
    const canUpdate = can('users.update');
    const canDelete = can('users.delete') && !isSelf && isActive;

    return (
        <RowActionsMenu
            label={`Acciones de ${user.name}`}
            items={[
                canUpdate
                    ? {
                          key: 'roles',
                          label: 'Asignar roles',
                          icon: Shield,
                          onSelect: () => onAssignRoles(user),
                      }
                    : null,
                canUpdate
                    ? {
                          key: 'edit',
                          label: 'Editar',
                          icon: Pencil,
                          onSelect: () => onEdit(user),
                      }
                    : null,
                canDelete
                    ? {
                          key: 'delete',
                          label: 'Desactivar',
                          icon: Trash2,
                          tone: 'danger' as const,
                          separatorBefore: true,
                          onSelect: () => onDelete(user),
                      }
                    : null,
                ! isActive && canUpdate && onReactivate
                    ? {
                          key: 'reactivate',
                          label: 'Reactivar',
                          icon: UserCheck,
                          separatorBefore: true,
                          onSelect: () => onReactivate(user),
                      }
                    : null,
            ].filter((item): item is NonNullable<typeof item> => Boolean(item))}
        />
    );
}

export function UsersTable({
    users,
    filters,
    roleOptions = [],
    onEdit,
    onDelete,
    onAssignRoles,
    onReactivate,
}: Props) {
    const { auth } = usePage().props as { auth: Auth };
    const currentUserId = auth.user?.id;
    const activeRole = (filters.role?.trim() || 'all') as RoleFilter;

    const visit = useCallback(
        (params: Partial<UsersFilters> & { page?: number }) => {
            if (!isBrowserOnline()) {
                toast.info(
                    'Sin conexión. Los filtros se habilitan al reconectar.',
                );

                return;
            }

            const nextRole = Object.prototype.hasOwnProperty.call(params, 'role')
                ? params.role
                : filters.role;

            router.get(
                '/usuarios',
                {
                    search: params.search ?? filters.search,
                    role:
                        nextRole && nextRole !== 'all' ? nextRole : undefined,
                    sort: params.sort ?? filters.sort,
                    direction: params.direction ?? filters.direction,
                    per_page: params.per_page ?? filters.per_page,
                    page: params.page ?? 1,
                },
                {
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                },
            );
        },
        [filters],
    );

    const roleFilterOptions = useMemo<readonly FilterChip<RoleFilter>[]>(
        () => [
            {
                value: 'all',
                label: 'Todos los roles',
                tone: 'default',
            },
            {
                value: 'none',
                label: 'Sin roles',
                tone: 'warning',
            },
            ...roleOptions.map((role) => ({
                value: role.name,
                label: role.name,
            })),
        ],
        [roleOptions],
    );

    const sort: SortState | null = filters.sort
        ? { key: filters.sort, direction: filters.direction }
        : null;

    const columns = useMemo<DataTableColumn<UserItem>[]>(
        () => [
            {
                key: 'name',
                header: 'Nombre',
                sortable: true,
                cell: (user) => (
                    <div className="flex min-w-0 flex-col leading-tight">
                        <span className="flex items-center gap-2 truncate text-sm font-semibold text-foreground">
                            {user.name}
                            {user.is_active === false ? (
                                <StatBadge
                                    label="Inactivo"
                                    value=""
                                    variant="default"
                                />
                            ) : null}
                            {user.pending_sync ? (
                                <StatBadge
                                    label="En dispositivo"
                                    value=""
                                    variant="warning"
                                />
                            ) : null}
                        </span>
                        <span className="truncate text-xs text-muted-foreground">
                            {user.email}
                        </span>
                    </div>
                ),
            },
            {
                key: 'roles_count',
                header: 'Roles',
                sortable: true,
                cell: (user) => (
                    <span className="text-xs text-muted-foreground">
                        {user.roles_count}
                    </span>
                ),
            },
            {
                key: 'place',
                header: 'Lugar',
                cell: (user) => {
                    const assigned =
                        user.places && user.places.length > 0
                            ? user.places
                            : user.place
                              ? [user.place]
                              : [];
                    const grouped = new Map<string, string[]>();

                    assigned.forEach((place) => {
                        const site = place.site?.name?.trim() || '';
                        const current = grouped.get(site) ?? [];
                        current.push(place.name);
                        grouped.set(site, current);
                    });

                    const label =
                        grouped.size === 0
                            ? '—'
                            : [...grouped.entries()]
                                  .map(([site, names]) =>
                                      site
                                          ? `${site}: ${names.join(', ')}`
                                          : names.join(', '),
                                  )
                                  .join(' · ');

                    return (
                        <span
                            className="block max-w-48 truncate text-xs text-muted-foreground"
                            title={label}
                        >
                            {label}
                        </span>
                    );
                },
            },
            {
                key: 'document_number',
                header: 'Documento',
                cell: (user) => (
                    <span className="text-xs text-muted-foreground">
                        {user.document_number
                            ? `${(user.document_type ?? 'dni').toUpperCase()} ${user.document_number}`
                            : '—'}
                    </span>
                ),
            },
            {
                key: 'phone',
                header: 'Celular',
                cell: (user) => (
                    <span className="text-xs text-muted-foreground">
                        {user.phone || '—'}
                    </span>
                ),
            },
            {
                key: 'created_at',
                header: 'Creado',
                sortable: true,
                cell: (user) => (
                    <span className="text-xs text-muted-foreground">
                        {formatDate(user.created_at)}
                    </span>
                ),
            },
            {
                key: 'acciones',
                header: <span className="md:sr-only">Acciones</span>,
                align: 'right',
                showInMobile: true,
                className: 'w-12',
                cell: (user) => (
                    <div className="flex justify-end">
                        <UserActions
                            user={user}
                            currentUserId={currentUserId}
                            onEdit={onEdit}
                            onDelete={onDelete}
                            onAssignRoles={onAssignRoles}
                            onReactivate={onReactivate}
                        />
                    </div>
                ),
            },
        ],
        [currentUserId, onAssignRoles, onDelete, onEdit, onReactivate],
    );

    return (
        <DataTable
            columns={columns}
            data={users.data}
            rowKey={(user) => user.id}
            sort={sort}
            onSortChange={(next) => {
                if (!next) {
                    visit({ sort: 'name', direction: 'asc', page: 1 });
                    return;
                }

                visit({
                    sort: next.key as SortKey,
                    direction: next.direction,
                    page: 1,
                });
            }}
            ariaLiveMessage={`${users.total} usuarios encontrados`}
            toolbar={
                <DataToolbar
                    search={filters.search}
                    onSearchChange={(search) => visit({ search, page: 1 })}
                    placeholder="Buscar por nombre, correo, documento o celular..."
                >
                    <FilterChips
                        ariaLabel="Filtrar por rol"
                        value={activeRole}
                        onChange={(value) =>
                            visit({
                                role: value === 'all' ? null : value,
                                page: 1,
                            })
                        }
                        options={roleFilterOptions}
                        className="min-w-44"
                    />
                </DataToolbar>
            }
            footer={
                <DataPagination
                    meta={asPaginated(users, '/usuarios')}
                    onPerPageChange={(per_page) => visit({ per_page, page: 1 })}
                    preservedQuery={{
                        search: filters.search || undefined,
                        role:
                            filters.role && filters.role !== 'all'
                                ? filters.role
                                : undefined,
                        per_page: filters.per_page,
                        sort: filters.sort,
                        direction: filters.direction,
                    }}
                />
            }
            emptyState={
                <EmptyState
                    icon={Users}
                    title={
                        filters.search ||
                        (filters.role && filters.role !== 'all')
                            ? 'Sin resultados'
                            : 'Aún no hay usuarios'
                    }
                    description={
                        filters.search ||
                        (filters.role && filters.role !== 'all')
                            ? 'Prueba con otro filtro o limpia la búsqueda.'
                            : 'Crea el primer usuario para asignarle roles.'
                    }
                />
            }
        />
    );
}
