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

export default function Dashboard({ stats, recentPosts, profile }) {
    const area = usePage().props.auth.area;

    return (
        <WriterLayout header={<h1 className="text-xl font-semibold text-slate-900">Your dashboard</h1>}>
            <Head title="Your dashboard" />
            <div className="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
                <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 className="font-medium text-slate-900">{profile.name}</h2>
                    <p className="truncate text-sm text-slate-500">{profile.email}</p>
                    <Link href={route(`${area}.profile.edit`)} className={`${secondaryButtonClass} mt-4`}>
                        Profile settings
                    </Link>
                </section>
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Stat label="My posts" value={stats.posts} />
                    <Stat label="Drafts" value={stats.drafts} />
                    <Stat label="Published" value={stats.published} />
                    <Stat label="Shared contacts" value={stats.shared_contacts} />
                </div>
                <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div className="mb-3 flex items-center justify-between gap-3">
                        <h2 className="font-medium text-slate-900">Recent posts</h2>
                        <Link href={route(`${area}.posts.index`)} className="text-sm font-medium text-slate-700 underline">
                            My posts
                        </Link>
                    </div>
                    {recentPosts.length === 0 ? (
                        <EmptyState title="You have not written a post yet" action={<Link href={route(`${area}.posts.create`)} className={secondaryButtonClass}>Write a post</Link>}>
                            Drafts and published posts you create will appear here.
                        </EmptyState>
                    ) : (
                        <ul className="divide-y divide-slate-100 text-sm">
                            {recentPosts.map((post) => (
                                <li key={post.id} className="flex items-center justify-between gap-3 py-2">
                                    <Link href={route(`${area}.posts.show`, post.id)} className="truncate font-medium text-slate-900 underline">
                                        {post.title}
                                    </Link>
                                    <span className="shrink-0 text-slate-500">{post.status}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </WriterLayout>
    );
}
