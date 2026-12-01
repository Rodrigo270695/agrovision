import { router } from '@inertiajs/react';
import { useState } from 'react';
import { AppDeleteModal } from '@/components/shared/app-delete-modal';
import type { UserItem } from '@/components/users/users-table';

type Props = {
    open: boolean;
    user: UserItem | null;
    onClose: () => void;
};

export function UserDeleteModal({ open, user, onClose }: Props) {
    const [processing, setProcessing] = useState(false);

    const handleClose = () => {
        if (processing) {
            return;
        }

        onClose();
    };

    const handleConfirm = () => {
        if (!user || processing) {
            return;
        }

        setProcessing(true);

        router.delete(`/usuarios/${user.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                setProcessing(false);
                onClose();
            },
            onError: () => {
                setProcessing(false);
            },
            onFinish: () => {
                setProcessing(false);
            },
        });
    };

    return (
        <AppDeleteModal
            open={open}
            onClose={handleClose}
            onConfirm={handleConfirm}
            title="Desactivar usuario"
            description="El usuario no podrá ingresar, pero se conservan sus inspecciones, inducciones y demás registros."
            itemName={user?.name}
            confirmLabel="Desactivar usuario"
            processing={processing}
        />
    );
}
