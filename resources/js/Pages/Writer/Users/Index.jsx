import ConfirmDialog from '@/Components/ConfirmDialog';
import DangerButton from '@/Components/DangerButton';
import EmptyState from '@/Components/EmptyState';
import FlashMessages from '@/Components/FlashMessages';
import PrimaryButton from '@/Components/PrimaryButton';
import WriterLayout from '@/Layouts/WriterLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export default function Index({ users }) {
    const userError = usePage().props.errors?.user;
    const canManageUsers = usePage().props.auth?.can?.manageUsers === true;
    const [pending, setPending] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [impersonating, setImpersonating] = useState(null);

    const destroy = () => {
        if (!pending) {
            return;
        }

        setDeleting(true);
        router.delete(route('tenant.admin.users.destroy', pending.id), {
            onFinish: () => {
                setDeleting(false);
                setPending(null);
            },
        });
    };

    const impersonate = () => {
        if (!impersonating) {
            return;
        }

        router.post(route('tenant.admin.users.impersonate', impersonating.id));
    };

    return (
        <WriterLayout
            header={
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">
                        Users
                    </h2>
                    {canManageUsers && (
                        <Link href={route('tenant.admin.users.create')}>
                            <PrimaryButton>Add user</PrimaryButton>
                        </Link>
                    )}
                </div>
            }
        >
            <Head title="Users" />

            <div className="py-12">
                <div className="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <FlashMessages />
                    {userError && (
                        <div className="mb-4 rounded-md bg-red-50 p-4 text-sm text-red-700">
                            {userError}
                        </div>
                    )}

                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                        <table className="min-w-full divide-y divide-gray-200">
                            <thead className="bg-gray-50">
                                <tr>
                                    {['Name', 'Email', 'Role', 'Added', 'Actions'].map(
                                        (heading) => (
                                            <th
                                                key={heading}
                                                className={`px-4 py-3 text-xs font-medium text-slate-500 ${
                                                    heading === 'Actions'
                                                        ? 'text-right'
                                                        : 'text-left'
                                                }`}
                                            >
                                                {heading}
                                            </th>
                                        ),
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-200 bg-white">
                                {users.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="px-6 py-8">
                                            <EmptyState title="No users yet">
                                                People you add for this tenant will appear in this list.
                                            </EmptyState>
                                        </td>
                                    </tr>
                                )}
                                {users.map((user) => (
                                    <tr key={user.id}>
                                        <td className="px-6 py-4 text-sm text-gray-900">
                                            {user.name}
                                            {user.is_self ? ' (you)' : ''}
                                            {user.is_owner && (
                                                <span className="ms-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">
                                                    Owner
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-6 py-4 text-sm text-gray-900">
                                            {user.email}
                                        </td>
                                        <td className="px-6 py-4 text-sm text-gray-700">
                                            {user.role_label}
                                        </td>
                                        <td className="px-6 py-4 text-sm text-gray-500">
                                            {user.created_at}
                                        </td>
                                        <td className="space-x-3 px-6 py-4 text-right text-sm">
                                            {user.role === 'writer' && !user.is_self && (
                                                <button
                                                    type="button"
                                                    className="text-sm font-medium text-slate-700 underline"
                                                    onClick={() => setImpersonating(user)}
                                                >
                                                    Impersonate
                                                </button>
                                            )}
                                            {canManageUsers && (
                                                <Link
                                                    href={route(
                                                        'tenant.admin.users.edit',
                                                        user.id,
                                                    )}
                                                    className="text-gray-600 underline"
                                                >
                                                    Edit
                                                </Link>
                                            )}
                                            {canManageUsers && user.can_delete && (
                                                <DangerButton
                                                    type="button"
                                                    onClick={() => setPending(user)}
                                                >
                                                    Delete
                                                </DangerButton>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <ConfirmDialog
                show={pending !== null}
                title={pending ? `Delete ${pending.name}?` : 'Delete user?'}
                confirmLabel="Delete user"
                processing={deleting}
                onClose={() => setPending(null)}
                onConfirm={destroy}
            >
                The user will lose access to this tenant. Their posts stay in place until you delete them separately.
            </ConfirmDialog>
            <ConfirmDialog
                show={impersonating !== null}
                title={impersonating ? `Sign in as ${impersonating.email}?` : 'Sign in as this user?'}
                confirmLabel="Impersonate"
                tone="primary"
                onClose={() => setImpersonating(null)}
                onConfirm={impersonate}
            >
                You will use this tenant as that user. Stop impersonating from the banner to return to your admin account.
            </ConfirmDialog>
        </WriterLayout>
    );
}
