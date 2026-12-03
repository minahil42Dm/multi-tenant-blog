import Dropdown from '@/Components/Dropdown';
import ImpersonationBanner from '@/Components/ImpersonationBanner';
import TenantBrandMark from '@/Components/TenantBrandMark';
import TenantFooter from '@/Components/TenantFooter';
import { Link, usePage } from '@inertiajs/react';

const itemClass = (active) =>
    `flex min-h-10 items-center rounded-lg px-3 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-white ${
        active ? 'bg-white text-slate-900' : 'text-slate-200 hover:bg-slate-800 hover:text-white'
    }`;

export default function TenantUserLayout({ header, children }) {
    const { auth, impersonation, branding } = usePage().props;
    const user = auth.user;
    const area = auth.area;
    const accent = { backgroundColor: branding.color };

    const items = [
        ['dashboard', 'My dashboard', route(`${area}.dashboard`), route().current(`${area}.dashboard`)],
        ['posts', 'My posts', route(`${area}.posts.index`), route().current(`${area}.posts.*`)],
        ['contacts', 'My contacts', route(`${area}.contacts.index`), route().current(`${area}.contacts.*`)],
        ['profile', 'Profile', route(`${area}.profile.edit`), route().current(`${area}.profile.*`)],
    ];

    return (
        <div className="flex min-h-screen flex-col bg-gray-100">
            <ImpersonationBanner />
            <div className="flex flex-1">
                <aside className="hidden w-60 shrink-0 bg-gray-900 text-white md:block">
                    <div className="border-b border-white/10 px-4 py-4">
                        <Link href={route(`${area}.dashboard`)} className="text-white">
                            <TenantBrandMark branding={branding} />
                        </Link>
                        <p className="mt-2 text-xs font-semibold uppercase tracking-wide text-gray-300">Your work</p>
                    </div>
                    <nav className="space-y-1 p-3">
                        {items.map(([key, label, href, active]) => (
                            <Link
                                key={key}
                                href={href}
                                className={`block rounded-md px-3 py-2 text-sm font-medium ${active ? 'text-white' : 'text-gray-200 hover:bg-white/10'}`}
                                style={active ? accent : undefined}
                            >
                                {label}
                            </Link>
                        ))}
                    </nav>
                </aside>
                <div className="flex min-w-0 flex-1 flex-col">
                    <header className="border-b border-t-4 bg-white" style={{ borderTopColor: branding.color }}>
                        <div className="flex items-center justify-between px-4 py-3 sm:px-6">
                            <div>
                                <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">Your workspace</p>
                                <p className="text-sm text-gray-800">{user.name}</p>
                            </div>
                            <Dropdown>
                                <Dropdown.Trigger>
                                    <button type="button" className="text-sm font-medium text-gray-700">
                                        Account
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
                                <Link
                                    key={key}
                                    href={href}
                                    className={`flex min-h-10 items-center whitespace-nowrap rounded-lg px-3 text-sm font-medium ${
                                        active ? 'text-white' : 'bg-white text-slate-700'
                                    }`}
                                    style={active ? accent : undefined}
                                >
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
