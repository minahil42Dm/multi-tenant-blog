import Dropdown from '@/Components/Dropdown';
import ImpersonationBanner from '@/Components/ImpersonationBanner';
import TenantBrandMark from '@/Components/TenantBrandMark';
import TenantFooter from '@/Components/TenantFooter';
import { Link, usePage } from '@inertiajs/react';

const itemClass = (active) =>
    `flex min-h-10 items-center rounded-lg px-3 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 ${
        active ? 'bg-slate-900 text-white' : 'text-slate-700 hover:bg-slate-100'
    }`;

export default function TenantAdminLayout({ header, children }) {
    const { auth, impersonation, branding } = usePage().props;
    const user = auth.user;
    const area = auth.area;

    const items = [
        ['dashboard', 'Dashboard', route(`${area}.dashboard`), route().current(`${area}.dashboard`)],
        ['posts', 'Posts', route(`${area}.posts.index`), route().current(`${area}.posts.*`)],
        ['contacts', 'Contacts', route(`${area}.contacts.index`), route().current(`${area}.contacts.*`)],
        ['users', 'Users', route(`${area}.users.index`), route().current(`${area}.users.*`)],
        ['settings', 'Settings', route(`${area}.settings.edit`), route().current(`${area}.settings.*`)],
        ['profile', 'Profile', route(`${area}.profile.edit`), route().current(`${area}.profile.*`)],
    ];

    return (
        <div className="flex min-h-screen flex-col bg-slate-100 text-slate-900">
            <ImpersonationBanner />
            <div className="flex flex-1">
                <aside
                    className="hidden w-60 shrink-0 border-r border-t-4 border-gray-200 bg-white md:block"
                    style={{ borderTopColor: branding.color }}
                >
                    <div className="border-b border-gray-200 px-4 py-4">
                        <Link href={route(`${area}.dashboard`)}>
                            <TenantBrandMark branding={branding} />
                        </Link>
                        <p className="mt-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
                            Tenant administration
                        </p>
                    </div>
                    <nav className="space-y-1 p-3">
                        {items.map(([key, label, href, active]) => (
                            <Link key={key} href={href} className={itemClass(active)}>
                                {label}
                            </Link>
                        ))}
                        {(branding.sidebar_links ?? []).map((link) => (
                            <a
                                key={`${link.order}-${link.url}`}
                                href={link.url}
                                target="_blank"
                                rel="noopener noreferrer nofollow"
                                className="block rounded-md px-3 py-2 text-sm text-gray-500 hover:bg-gray-100"
                            >
                                {link.label}
                            </a>
                        ))}
                    </nav>
                </aside>
                <div className="flex min-w-0 flex-1 flex-col">
                    <header className="border-b border-t-4 border-gray-200 bg-white" style={{ borderTopColor: branding.color }}>
                        <div className="flex items-center justify-between px-4 py-3 sm:px-6">
                            <div className="md:hidden">
                                <Link href={route(`${area}.dashboard`)}>
                                    <TenantBrandMark branding={branding} />
                                </Link>
                            </div>
                            <p className="hidden text-sm text-gray-500 md:block">Administration</p>
                            <Dropdown>
                                <Dropdown.Trigger>
                                    <button type="button" className="text-sm font-medium text-gray-700">
                                        {user.name}
                                    </button>
                                </Dropdown.Trigger>
                                <Dropdown.Content>
                                    <Dropdown.Link href={route(`${area}.profile.edit`)}>Profile</Dropdown.Link>
                                    <Dropdown.Link
                                        href={route(impersonation ? 'writer.impersonation.stop' : 'writer.logout')}
                                        method="post"
                                        as="button"
                                    >
                                        {impersonation ? 'Stop impersonating' : 'Log Out'}
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>
                        <nav className="flex gap-2 overflow-x-auto px-4 pb-3 md:hidden">
                            {items.map(([key, label, href, active]) => (
                                <Link key={key} href={href} className={itemClass(active) + ' whitespace-nowrap'}>
                                    {label}
                                </Link>
                            ))}
                        </nav>
                    </header>
                    {header && (
                        <div className="border-b border-gray-200 bg-white">
                            <div className="px-4 py-6 sm:px-6">{header}</div>
                        </div>
                    )}
                    <main className="flex-1">{children}</main>
                    <TenantFooter branding={branding} />
                </div>
            </div>
        </div>
    );
}
