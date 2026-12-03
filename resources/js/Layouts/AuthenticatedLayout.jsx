import Dropdown from '@/Components/Dropdown';
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';

function Item({ href, active, children, onClick }) {
    return (
        <Link
            href={href}
            onClick={onClick}
            className={`flex min-h-10 items-center rounded-lg px-3 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-white ${
                active ? 'bg-white text-slate-900' : 'text-slate-200 hover:bg-slate-800 hover:text-white'
            }`}
        >
            {children}
        </Link>
    );
}

export default function AuthenticatedLayout({ header, children }) {
    const { user, can } = usePage().props.auth;
    const [open, setOpen] = useState(false);
    const close = () => setOpen(false);

    const links = (
        <>
            <Item href={route('dashboard')} active={route().current('dashboard')} onClick={close}>
                Dashboard
            </Item>
            {can?.accessAdmin && (
                <Item href={route('admin.dashboard')} active={route().current('admin.dashboard')} onClick={close}>
                    Central admin
                </Item>
            )}
            {can?.viewTenants && (
                <Item href={route('admin.tenants.index')} active={route().current('admin.tenants.*')} onClick={close}>
                    Tenants
                </Item>
            )}
        </>
    );

    return (
        <div className="min-h-screen bg-slate-100 text-slate-900">
            <a
                href="#main"
                className="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-white focus:px-3 focus:py-2"
            >
                Skip to content
            </a>
            <div className="flex min-h-screen">
                <aside className="hidden w-60 shrink-0 flex-col bg-slate-900 md:flex">
                    <div className="border-b border-white/10 px-4 py-4">
                        <Link href={route('dashboard')} className="text-sm font-semibold text-white">
                            Platform
                        </Link>
                        <p className="mt-1 text-xs text-slate-400">Central administration</p>
                    </div>
                    <nav className="flex flex-1 flex-col gap-1 p-3">{links}</nav>
                </aside>
                <div className="flex min-w-0 flex-1 flex-col">
                    <header className="border-b border-slate-200 bg-white">
                        <div className="flex items-center justify-between gap-3 px-4 py-3 sm:px-6">
                            <button
                                type="button"
                                className="inline-flex min-h-10 min-w-10 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 md:hidden"
                                aria-expanded={open}
                                aria-controls="platform-nav"
                                onClick={() => setOpen((value) => !value)}
                            >
                                <span className="sr-only">{open ? 'Close menu' : 'Open menu'}</span>
                                <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                                    <path strokeLinecap="round" strokeWidth="2" d={open ? 'M6 6l12 12M18 6L6 18' : 'M4 7h16M4 12h16M4 17h16'} />
                                </svg>
                            </button>
                            <p className="hidden text-sm text-slate-500 md:block">Platform</p>
                            <Dropdown>
                                <Dropdown.Trigger>
                                    <button
                                        type="button"
                                        className="inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-slate-700 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900"
                                    >
                                        {user.name}
                                    </button>
                                </Dropdown.Trigger>
                                <Dropdown.Content>
                                    <Dropdown.Link href={route('profile.edit')}>Profile</Dropdown.Link>
                                    <Dropdown.Link href={route('logout')} method="post" as="button">
                                        Log Out
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>
                        {open && (
                            <nav id="platform-nav" className="space-y-1 border-t border-slate-200 bg-slate-900 p-3 md:hidden">
                                {links}
                                <Item href={route('profile.edit')} onClick={close}>
                                    Profile
                                </Item>
                            </nav>
                        )}
                    </header>
                    {header && (
                        <div className="border-b border-slate-200 bg-white">
                            <div className="px-4 py-5 sm:px-6">{header}</div>
                        </div>
                    )}
                    <main id="main" className="flex-1">
                        {children}
                    </main>
                </div>
            </div>
        </div>
    );
}
