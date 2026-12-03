const tones = {
    provisioning: 'bg-amber-100 text-amber-800',
    active: 'bg-green-100 text-green-800',
    failed: 'bg-red-100 text-red-800',
    suspended: 'bg-red-100 text-red-800',
};

export default function TenantStatusBadge({ tenant }) {
    return (
        <>
            <span
                className={`inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ${
                    tones[tenant.status] ?? 'bg-gray-100 text-gray-800'
                }`}
            >
                {tenant.status_label}
            </span>
            {tenant.suspended_at && (
                <p className="mt-1 text-xs text-gray-500">
                    Since {tenant.suspended_at}
                </p>
            )}
            {tenant.is_failed && tenant.provisioning_failed_at && (
                <p className="mt-1 text-xs text-gray-500">
                    Failed {tenant.provisioning_failed_at}
                </p>
            )}
        </>
    );
}
