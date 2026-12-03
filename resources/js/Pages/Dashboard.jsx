import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage } from '@inertiajs/react';

export default function Dashboard() {
    const { can } = usePage().props.auth;

    return (
        <AuthenticatedLayout
            header={
                <h1 className="text-xl font-semibold text-slate-900">Dashboard</h1>
            }
        >
            <Head title="Dashboard" />

            <div className="py-12">
                <div className="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <div className="rounded-xl border border-slate-200 bg-white shadow-sm">
                        <div className="p-6 text-slate-900">
                            You're logged in!
                            {can?.accessAdmin && (
                                <Link
                                    href={route('admin.dashboard')}
                                    className="ms-2 text-sm text-gray-600 underline"
                                >
                                    Open central admin
                                </Link>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
