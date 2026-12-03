import TenantAdminLayout from '@/Layouts/TenantAdminLayout';
import TenantUserLayout from '@/Layouts/TenantUserLayout';
import { usePage } from '@inertiajs/react';

export default function WriterLayout(props) {
    const area = usePage().props.auth?.area;
    const Layout = area === 'tenant.admin' ? TenantAdminLayout : TenantUserLayout;

    return <Layout {...props} />;
}
