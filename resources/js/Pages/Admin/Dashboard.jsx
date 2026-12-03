import { primaryButtonClass } from '@/Components/buttonStyles';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage } from '@inertiajs/react';

export default function Dashboard({ tenantCount, roleLabel }) {
    const can = usePage().props.auth.can ?? {};

    return (
        <AuthenticatedLayout
            header={<h1 className="text-xl font-semibold text-slate-900">Central admin</h1>}
        >
            <Head title="Central admin" />

            <div className="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
                <section className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                    <p className="text-sm text-slate-600">
                        Signed in as <span className="font-medium text-slate-900">{roleLabel}</span>
                        {!can.manageTenants && ' (read-only access)'}
                    </p>
                    <p className="mt-3 text-3xl font-semibold tracking-tight text-slate-900">{tenantCount}</p>
                    <p className="text-sm text-slate-600">
                        {tenantCount === 1 ? 'tenant' : 'tenants'} registered on the central database.
                    </p>
                    {can.viewTenants && (
                        <Link href={route('admin.tenants.index')} className={`${primaryButtonClass} mt-6`}>
                            {can.manageTenants ? 'Manage tenants' : 'View tenants'}
                        </Link>
                    )}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
