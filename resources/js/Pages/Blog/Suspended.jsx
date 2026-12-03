import { Head } from '@inertiajs/react';

export default function Suspended({ tenantName, reason = 'suspended' }) {
    const title =
        reason === 'provisioning'
            ? 'This site is being set up'
            : reason === 'failed'
              ? 'This site is unavailable'
              : 'This site is suspended';
    const detail =
        reason === 'provisioning'
            ? 'is still being set up.'
            : reason === 'failed'
              ? 'could not be set up.'
              : 'is temporarily unavailable.';

    return (
        <div className="flex min-h-screen items-center justify-center bg-gray-100 px-6">
            <Head title={title} />

            <div className="w-full max-w-md rounded-lg bg-white p-8 text-center shadow-sm">
                <h1 className="text-2xl font-semibold text-gray-900">{title}</h1>
                <p className="mt-4 text-sm text-gray-600">
                    {tenantName ? `${tenantName} ${detail}` : 'This blog is temporarily unavailable.'}{' '}
                    Please check back later.
                </p>
            </div>
        </div>
    );
}
