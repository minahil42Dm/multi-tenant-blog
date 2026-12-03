import ConfirmDialog from '@/Components/ConfirmDialog';
import FlashMessages from '@/Components/FlashMessages';
import { primaryButtonClass, secondaryButtonClass } from '@/Components/buttonStyles';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';

function ImpersonateButton({ tenant, writer, csrfToken }) {
    const formRef = useRef(null);
    const allowSubmit = useRef(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirming, setConfirming] = useState(false);

    const submit = (event) => {
        if (allowSubmit.current) {
            setSubmitting(true);

            return;
        }

        event.preventDefault();
        setConfirming(true);
    };

    return (
        <>
            <form
                ref={formRef}
                method="post"
                action={route('admin.tenants.writers.impersonate', [tenant.id, writer.id])}
                onSubmit={submit}
            >
                <input type="hidden" name="_token" value={csrfToken} />
                <button type="submit" disabled={submitting} className={secondaryButtonClass}>
                    {submitting ? 'Opening…' : 'Impersonate'}
                </button>
            </form>
            <ConfirmDialog
                show={confirming}
                title={`Sign in as ${writer.email}?`}
                confirmLabel="Impersonate"
                tone="primary"
                processing={submitting}
                onClose={() => setConfirming(false)}
                onConfirm={() => {
                    allowSubmit.current = true;
                    setConfirming(false);
                    formRef.current?.requestSubmit();
                }}
            >
                This opens {tenant.name} as its default owner. The session is recorded in the audit log.
            </ConfirmDialog>
        </>
    );
}

export default function Index({ tenant, writers, csrfToken }) {
    const can = usePage().props.auth.can ?? {};
    const showActions = writers.some((writer) => writer.can_impersonate);

    return (
        <AuthenticatedLayout
            header={
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">
                        Users for {tenant.name}
                    </h2>
                    {can.manageTenantUsers && !tenant.is_suspended && (
                        <Link
                            href={route('admin.tenants.writers.create', tenant.id)}
                            className={primaryButtonClass}
                        >
                            Add user
                        </Link>
                    )}
                </div>
            }
        >
            <Head title={`Users for ${tenant.name}`} />

            <div className="py-12">
                <div className="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <FlashMessages />

                    <p className="mb-4 text-sm text-gray-600">
                        {tenant.domain ? (
                            <>
                                Users sign in at{' '}
                                <span className="font-medium text-gray-900">
                                    {tenant.domain}/login
                                </span>
                                .
                            </>
                        ) : (
                            'This tenant has no domain, so its users cannot sign in.'
                        )}
                    </p>

                    {tenant.is_suspended && can.impersonateTenantUsers && (
                        <p className="mb-4 text-sm text-amber-700">
                            Impersonation is unavailable while the tenant is suspended.
                        </p>
                    )}

                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                        <table className="min-w-full divide-y divide-gray-200">
                            <thead className="bg-gray-50">
                                <tr>
                                    {['Name', 'Email', 'Role', 'Added'].map((heading) => (
                                        <th
                                            key={heading}
                                            className="px-4 py-3 text-left text-xs font-medium text-slate-500"
                                        >
                                            {heading}
                                        </th>
                                    ))}
                                    {showActions && (
                                        <th className="px-4 py-3 text-left text-xs font-medium text-slate-500">
                                            Actions
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-200 bg-white">
                                {writers.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={showActions ? 5 : 4}
                                            className="px-6 py-4 text-sm text-gray-500"
                                        >
                                            No users yet.
                                        </td>
                                    </tr>
                                )}
                                {writers.map((writer) => (
                                    <tr key={writer.id}>
                                        <td className="px-6 py-4 text-sm text-gray-900">
                                            {writer.name}
                                        </td>
                                        <td className="px-6 py-4 text-sm text-gray-900">
                                            {writer.email}
                                        </td>
                                        <td className="px-6 py-4 text-sm text-gray-700">
                                            {writer.role_label}
                                            {writer.is_owner && ' (owner)'}
                                        </td>
                                        <td className="px-6 py-4 text-sm text-gray-500">
                                            {writer.created_at}
                                        </td>
                                        {showActions && (
                                            <td className="px-6 py-4 text-sm">
                                                {writer.can_impersonate && (
                                                    <ImpersonateButton
                                                        tenant={tenant}
                                                        writer={writer}
                                                        csrfToken={csrfToken}
                                                    />
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <div className="mt-6">
                        <Link
                            href={route('admin.tenants.index')}
                            className="text-sm text-gray-600 underline hover:text-gray-900"
                        >
                            Back to tenants
                        </Link>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
