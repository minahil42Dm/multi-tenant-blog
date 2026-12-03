import ConfirmDialog from '@/Components/ConfirmDialog';
import DangerButton from '@/Components/DangerButton';
import WriterLayout from '@/Layouts/WriterLayout';
import Form from '@/Pages/Writer/Users/Form';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';

export default function Edit({ user, roles }) {
    const [confirming, setConfirming] = useState(false);
    const [deleting, setDeleting] = useState(false);

    const destroy = () => {
        setDeleting(true);
        router.delete(route('tenant.admin.users.destroy', user.id), {
            onFinish: () => setDeleting(false),
        });
    };

    return (
        <WriterLayout
            header={
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">
                        Edit {user.name}
                    </h2>
                    {user.can_delete && (
                        <DangerButton type="button" onClick={() => setConfirming(true)}>
                            Delete
                        </DangerButton>
                    )}
                </div>
            }
        >
            <Head title={`Edit ${user.name}`} />

            <div className="py-12">
                <div className="mx-auto max-w-7xl space-y-4 sm:px-6 lg:px-8">
                    {user.post_count > 0 && (
                        <p className="text-sm text-gray-600">
                            This user has {user.post_count}{' '}
                            {user.post_count === 1 ? 'post' : 'posts'}. Delete
                            those posts before deleting the user.
                        </p>
                    )}
                    <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <Form mode="edit" user={user} roles={roles} />
                    </div>
                </div>
            </div>
            <ConfirmDialog
                show={confirming}
                title={`Delete ${user.name}?`}
                confirmLabel="Delete user"
                processing={deleting}
                onClose={() => setConfirming(false)}
                onConfirm={destroy}
            >
                The user will lose access to this tenant.
            </ConfirmDialog>
        </WriterLayout>
    );
}
