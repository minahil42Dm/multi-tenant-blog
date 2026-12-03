import { primaryButtonClass, secondaryButtonClass } from '@/Components/buttonStyles';
import { Head, Link } from '@inertiajs/react';

export default function Welcome({ auth, laravelVersion, phpVersion }) {
    return (
        <>
            <Head title="Welcome" />
            <div className="flex min-h-screen flex-col bg-slate-100 text-slate-900">
                <header className="border-b border-slate-200 bg-white">
                    <div className="mx-auto flex max-w-5xl items-center justify-between gap-4 px-4 py-4 sm:px-6">
                        <p className="text-sm font-semibold">Multi-tenant blog</p>
                        <nav className="flex items-center gap-2">
                            {auth.user ? (
                                <Link href={route('dashboard')} className={primaryButtonClass}>
                                    Dashboard
                                </Link>
                            ) : (
                                <>
                                    <Link href={route('login')} className={secondaryButtonClass}>
                                        Log in
                                    </Link>
                                    <Link href={route('register')} className={primaryButtonClass}>
                                        Register
                                    </Link>
                                </>
                            )}
                        </nav>
                    </div>
                </header>
                <main className="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center px-4 py-16 sm:px-6">
                    <p className="text-sm font-medium text-slate-500">Central platform</p>
                    <h1 className="mt-2 max-w-2xl text-3xl font-semibold tracking-tight sm:text-4xl">
                        Run a separate blog for every tenant.
                    </h1>
                    <p className="mt-4 max-w-xl text-base leading-7 text-slate-600">
                        Create a tenant, give it a domain and an owner, then let that team publish on its own site.
                    </p>
                </main>
                <footer className="border-t border-slate-200 px-4 py-4 text-center text-xs text-slate-500">
                    Laravel {laravelVersion} · PHP {phpVersion}
                </footer>
            </div>
        </>
    );
}
