import { primaryButtonClass, secondaryButtonClass } from '@/Components/buttonStyles';
import ConfirmDialog from '@/Components/ConfirmDialog';
import DangerButton from '@/Components/DangerButton';
import FlashMessages from '@/Components/FlashMessages';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import TenantDomainList from '@/Components/TenantDomainList';
import TenantStatusBadge from '@/Components/TenantStatusBadge';
import TenantStatusButton from '@/Components/TenantStatusButton';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

function OwnerCredentials({ tenant, credentials, canManage }) {
    const [password, setPassword] = useState(null);
    const [visible, setVisible] = useState(false);
    const [busy, setBusy] = useState(false);
    const [resetting, setResetting] = useState(false);
    const [confirmReset, setConfirmReset] = useState(false);
    const [message, setMessage] = useState(null);

    const reveal = async () => {
        setBusy(true);
        setMessage(null);

        try {
            const response = await window.axios.post(
                route('admin.tenants.owner-credentials.reveal', tenant.id),
            );
            setPassword(response.data.password);
            setVisible(true);
        } catch (error) {
            setMessage(
                error.response?.status === 404
                    ? 'Credentials are no longer available. Reload the page.'
                    : 'The password could not be revealed.',
            );
        } finally {
            setBusy(false);
        }
    };

    const copy = async () => {
        if (password === null) {
            return;
        }

        try {
            await navigator.clipboard.writeText(password);
            setMessage('Password copied.');
        } catch {
            setMessage('Copying is not available in this browser.');
        }
    };

    const reset = () => {
        setResetting(true);
        router.post(route('admin.tenants.owner-credentials.reset', tenant.id), {}, {
            preserveScroll: true,
            onSuccess: () => {
                setPassword(null);
                setVisible(false);
                setConfirmReset(false);
            },
            onFinish: () => setResetting(false),
        });
    };

    return (
        <div className="mt-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 className="text-lg font-medium text-gray-900">First admin credentials</h3>
            <dl className="mt-4 divide-y divide-gray-200">
                <Detail label="Login URL">
                    {credentials.login_url ? (
                        <span className="break-all font-mono">{credentials.login_url}</span>
                    ) : (
                        'No primary domain'
                    )}
                </Detail>
                <Detail label="Email">
                    <span className="font-mono">{credentials.email ?? 'Unknown'}</span>
                </Detail>
                <Detail label="Password">
                    {credentials.available ? (
                        <div className="flex flex-wrap items-center gap-3">
                            <span className="font-mono">
                                {visible && password !== null ? password : '••••••••••••••••'}
                            </span>
                            {canManage && (
                                <>
                                    {visible ? (
                                        <SecondaryButton onClick={() => setVisible(false)}>Hide</SecondaryButton>
                                    ) : (
                                        <SecondaryButton onClick={reveal} disabled={busy}>
                                            {busy ? 'Revealing…' : 'Reveal'}
                                        </SecondaryButton>
                                    )}
                                    <SecondaryButton onClick={copy} disabled={password === null}>
                                        Copy
                                    </SecondaryButton>
                                </>
                            )}
                        </div>
                    ) : (
                        <div className="flex flex-wrap items-center gap-3">
                            <span className="text-gray-600">Credentials no longer available</span>
                            {canManage && (
                                <SecondaryButton onClick={() => setConfirmReset(true)} disabled={resetting}>
                                    {resetting ? 'Resetting…' : 'Reset password'}
                                </SecondaryButton>
                            )}
                        </div>
                    )}
                    {message && <p className="mt-2 text-xs text-gray-600">{message}</p>}
                </Detail>
            </dl>
            <p className="mt-2 text-xs text-gray-500">
                The generated password is stored encrypted until the owner changes it. Every reveal is
                recorded in the audit log.
            </p>
            <ConfirmDialog
                show={confirmReset}
                title="Generate a new owner password?"
                confirmLabel="Reset password"
                processing={resetting}
                onClose={() => setConfirmReset(false)}
                onConfirm={reset}
            >
                The current password stops working. The new password is generated on the server and can be revealed from this card.
            </ConfirmDialog>
        </div>
    );
}

function Detail({ label, children }) {
    return (
        <div className="py-4 sm:grid sm:grid-cols-3 sm:gap-4">
            <dt className="text-sm font-medium text-gray-500">{label}</dt>
            <dd className="mt-1 text-sm text-gray-900 sm:col-span-2 sm:mt-0">
                {children}
            </dd>
        </div>
    );
}

function DeleteTenant({ tenant, confirmation }) {
    const [confirming, setConfirming] = useState(false);
    const { data, setData, delete: destroy, processing, errors, reset, clearErrors } =
        useForm({ confirm_domain: '' });

    const close = () => {
        setConfirming(false);
        reset();
        clearErrors();
    };

    const submit = (event) => {
        event.preventDefault();
        destroy(route('admin.tenants.destroy', tenant.id), { preserveScroll: true });
    };

    return (
        <div className="mt-6 rounded-lg border border-red-200 bg-white p-6 shadow-sm">
            <h3 className="text-lg font-medium text-red-700">Delete tenant</h3>
            <p className="mt-1 text-sm text-gray-600">
                Permanently deletes {tenant.name}, its database, users, posts,
                domains and uploaded files. This cannot be undone.
            </p>
            {tenant.is_active && (
                <p className="mt-2 text-sm text-amber-700">
                    Suspend the tenant before deleting it.
                </p>
            )}
            {(tenant.is_provisioning || tenant.is_failed) && (
                <p className="mt-2 text-sm text-gray-600">
                    Deletes this unfinished tenant. A database created by this setup is removed. A
                    database that already existed is left untouched.
                </p>
            )}
            <DangerButton
                className="mt-4"
                disabled={tenant.is_active}
                onClick={() => setConfirming(true)}
            >
                Delete tenant
            </DangerButton>

            <Modal show={confirming} onClose={close}>
                <form onSubmit={submit} className="p-6">
                    <h2 className="text-lg font-medium text-gray-900">
                        Delete {tenant.name}?
                    </h2>
                    <p className="mt-1 text-sm text-gray-600">
                        Tenant ID <span className="font-mono">{tenant.id}</span>.
                        Its database and all of its content will be permanently
                        deleted. Type{' '}
                        <span className="font-mono font-semibold">{confirmation}</span>{' '}
                        to confirm.
                    </p>

                    <div className="mt-6">
                        <InputLabel htmlFor="confirm_domain" value="Confirmation" />
                        <TextInput
                            id="confirm_domain"
                            className="mt-1 block w-full"
                            value={data.confirm_domain}
                            autoComplete="off"
                            isFocused
                            onChange={(event) =>
                                setData('confirm_domain', event.target.value)
                            }
                        />
                        <InputError message={errors.confirm_domain} className="mt-2" />
                    </div>

                    <div className="mt-6 flex justify-end">
                        <SecondaryButton onClick={close} disabled={processing}>
                            Cancel
                        </SecondaryButton>
                        <DangerButton
                            className="ms-3"
                            disabled={
                                processing ||
                                data.confirm_domain.trim().toLowerCase() !== confirmation
                            }
                        >
                            {processing ? 'Deleting…' : 'Permanently delete'}
                        </DangerButton>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

export default function Show({ tenant, deleteConfirmation, ownerCredentials }) {
    const can = usePage().props.auth.can ?? {};

    useEffect(() => {
        if (!tenant.is_provisioning) {
            return undefined;
        }

        const timer = window.setInterval(() => {
            router.reload({
                only: ['tenant', 'ownerCredentials'],
                preserveScroll: true,
                preserveState: true,
            });
        }, 5000);

        return () => window.clearInterval(timer);
    }, [tenant.is_provisioning]);

    return (
        <AuthenticatedLayout
            header={
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">
                        {tenant.name}
                    </h2>
                    <div className="flex items-center gap-3">
                        {tenant.is_active && (
                            <Link
                                href={route('admin.tenants.branding.edit', tenant.id)}
                                className={secondaryButtonClass}
                            >
                                Branding
                            </Link>
                        )}
                        {can.manageTenants && (
                            <>
                                <Link
                                    href={route('admin.tenants.edit', tenant.id)}
                                    className={secondaryButtonClass}
                                >
                                    Edit tenant
                                </Link>
                                <TenantStatusButton tenant={tenant} redirectTo="show" />
                            </>
                        )}
                    </div>
                </div>
            }
        >
            <Head title={tenant.name} />

            <div className="py-12">
                <div className="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <FlashMessages />

                    {tenant.is_provisioning && (
                        <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                            Setup is running in the background. This page checks for a result every few seconds.
                            The login credentials appear here once the tenant is active.
                        </div>
                    )}

                    {tenant.is_failed && (
                        <div className="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-900">
                            <p className="font-medium">Provisioning failed.</p>
                            <p className="mt-1">{tenant.provisioning_error}</p>
                            {can.manageTenants && (
                                <button
                                    type="button"
                                    className={`${primaryButtonClass} mt-3`}
                                    onClick={() =>
                                        router.post(route('admin.tenants.provisioning.retry', tenant.id))
                                    }
                                >
                                    Retry
                                </button>
                            )}
                        </div>
                    )}

                    <div className="overflow-hidden rounded-xl border border-slate-200 bg-white px-6 shadow-sm">
                        <dl className="divide-y divide-gray-200">
                            <Detail label="Name">{tenant.name}</Detail>
                            <Detail label="Tenant ID">
                                <span className="font-mono">{tenant.id}</span>
                                <span className="block text-xs text-gray-500">
                                    Names the tenant&apos;s database and storage folder. It cannot be changed.
                                </span>
                            </Detail>
                            <Detail label="Status">
                                <TenantStatusBadge tenant={tenant} />
                            </Detail>
                            <Detail label="Domains">
                                <TenantDomainList domains={tenant.domains} />
                            </Detail>
                            <Detail label="Created">{tenant.created_at}</Detail>
                            <Detail label="Brand colors">
                                <span className="inline-flex flex-wrap items-center gap-4">
                                    {[
                                        ['Primary', tenant.brand_color],
                                        ['Accent', tenant.accent_color],
                                    ].map(([label, color]) =>
                                        color ? (
                                            <span key={label} className="inline-flex items-center gap-2">
                                                <span
                                                    className="inline-block h-5 w-5 rounded border border-gray-300"
                                                    style={{ backgroundColor: color }}
                                                />
                                                <span className="font-mono">{color}</span>
                                                <span className="text-gray-500">{label}</span>
                                            </span>
                                        ) : (
                                            <span key={label}>{label}: not set</span>
                                        ),
                                    )}
                                </span>
                            </Detail>
                            <Detail label="Logo">
                                {tenant.logo_url ? (
                                    <img
                                        src={tenant.logo_url}
                                        alt={`${tenant.name} logo`}
                                        className="h-16 w-auto rounded"
                                    />
                                ) : (
                                    'No logo'
                                )}
                            </Detail>
                            <Detail label="Posts">{tenant.post_count}</Detail>
                            <Detail label="Users">
                                <div className="flex items-center gap-4">
                                    <span>{tenant.writer_count}</span>
                                    {can.viewTenantUsers && (tenant.is_active || tenant.is_suspended) && (
                                        <Link
                                            href={route(
                                                'admin.tenants.writers.index',
                                                tenant.id,
                                            )}
                                            className="font-medium text-slate-700 underline"
                                        >
                                            View users
                                        </Link>
                                    )}
                                    {can.manageTenantUsers && tenant.is_active && (
                                            <Link
                                                href={route(
                                                    'admin.tenants.writers.create',
                                                    tenant.id,
                                                )}
                                                className="font-medium text-slate-700 underline"
                                            >
                                                Add user
                                            </Link>
                                        )}
                                </div>
                            </Detail>
                        </dl>
                    </div>

                    {ownerCredentials && (
                        <OwnerCredentials
                            tenant={tenant}
                            credentials={ownerCredentials}
                            canManage={can.manageOwnerCredentials === true}
                        />
                    )}

                    {can.manageTenants && deleteConfirmation && (
                        <DeleteTenant tenant={tenant} confirmation={deleteConfirmation} />
                    )}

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
