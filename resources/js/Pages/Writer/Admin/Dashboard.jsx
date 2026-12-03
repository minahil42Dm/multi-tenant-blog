import EmptyState from '@/Components/EmptyState';
import { secondaryButtonClass } from '@/Components/buttonStyles';
import WriterLayout from '@/Layouts/WriterLayout';
import { Head, Link, usePage } from '@inertiajs/react';

function Stat({ label, value }) {
    return (
        <div className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p className="text-sm text-slate-500">{label}</p>
            <p className="mt-1 text-2xl font-semibold tracking-tight text-slate-900">{value}</p>
        </div>
    );
}

export default function Dashboard({ stats, recentPosts, recentContacts }) {
    const area = usePage().props.auth.area;

    return (
        <WriterLayout header={<h1 className="text-xl font-semibold text-slate-900">Admin dashboard</h1>}>
            <Head title="Admin dashboard" />
            <div className="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Stat label="Users" value={stats.users} />
                    <Stat label="Admins / users" value={`${stats.admins} / ${stats.users_only}`} />
                    <Stat label="Posts" value={stats.posts} />
                    <Stat label="Contacts" value={stats.contacts} />
                </div>
                <div className="grid gap-4 sm:grid-cols-3">
                    <Stat label="Drafts" value={stats.drafts} />
                    <Stat label="Scheduled" value={stats.scheduled} />
                    <Stat label="Published" value={stats.published} />
                </div>
                <div className="grid gap-6 lg:grid-cols-2">
                    <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <div className="mb-3 flex items-center justify-between gap-3">
                            <h2 className="font-medium text-slate-900">Recent posts</h2>
                            <Link href={route(`${area}.posts.index`)} className="text-sm font-medium text-slate-700 underline">
                                All posts
                            </Link>
                        </div>
                        {recentPosts.length === 0 ? (
                            <EmptyState title="No posts yet" action={<Link href={route(`${area}.posts.create`)} className={secondaryButtonClass}>Write a post</Link>}>
                                Published and draft posts for this tenant will show up here.
                            </EmptyState>
                        ) : (
                            <ul className="divide-y divide-slate-100 text-sm">
                                {recentPosts.map((post) => (
                                    <li key={post.id} className="flex items-center justify-between gap-3 py-2">
                                        <Link href={route(`${area}.posts.show`, post.id)} className="truncate font-medium text-slate-900 underline">
                                            {post.title}
                                        </Link>
                                        <span className="shrink-0 text-slate-500">{post.status} · {post.author}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                    <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <div className="mb-3 flex items-center justify-between gap-3">
                            <h2 className="font-medium text-slate-900">Recent contacts</h2>
                            <Link href={route(`${area}.contacts.index`)} className="text-sm font-medium text-slate-700 underline">
                                All contacts
                            </Link>
                        </div>
                        {recentContacts.length === 0 ? (
                            <EmptyState title="No contacts yet" action={<Link href={route(`${area}.contacts.create`)} className={secondaryButtonClass}>Add a contact</Link>}>
                                Contacts you add or import for this tenant will show up here.
                            </EmptyState>
                        ) : (
                            <ul className="divide-y divide-slate-100 text-sm">
                                {recentContacts.map((contact) => (
                                    <li key={contact.id} className="py-2">
                                        <Link href={route(`${area}.contacts.show`, contact.id)} className="font-medium text-slate-900 underline">
                                            {contact.name}
                                        </Link>
                                        <span className="block truncate text-slate-500">{contact.email}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </div>
            </div>
        </WriterLayout>
    );
}
