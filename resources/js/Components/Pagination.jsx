import { Link } from '@inertiajs/react';

const paginationLabel = (label) =>
    label.replace('&laquo;', '«').replace('&raquo;', '»').replace(/<[^>]*>/g, '');

export default function Pagination({ pagination }) {
    if (!pagination || !pagination.total) {
        return null;
    }

    return (
        <div className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p className="text-sm text-slate-600">
                Showing {pagination.from}–{pagination.to} of {pagination.total}
            </p>
            {pagination.last_page > 1 && (
                <nav className="flex flex-wrap gap-1" aria-label="Pagination">
                    {pagination.links.map((link, index) =>
                        link.url ? (
                            <Link
                                key={`${link.label}-${index}`}
                                href={link.url}
                                preserveScroll
                                aria-current={link.active ? 'page' : undefined}
                                className={`inline-flex min-h-10 min-w-10 items-center justify-center rounded-lg border px-3 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 focus-visible:ring-offset-2 ${
                                    link.active
                                        ? 'border-slate-900 bg-slate-900 text-white'
                                        : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                                }`}
                            >
                                {paginationLabel(link.label)}
                            </Link>
                        ) : (
                            <span
                                key={`${link.label}-${index}`}
                                className="inline-flex min-h-10 items-center rounded-lg border border-slate-200 px-3 text-sm text-slate-400"
                            >
                                {paginationLabel(link.label)}
                            </span>
                        ),
                    )}
                </nav>
            )}
        </div>
    );
}
