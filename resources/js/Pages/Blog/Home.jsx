import EmptyState from '@/Components/EmptyState';
import BlogLayout from '@/Layouts/BlogLayout';
import { Head, Link } from '@inertiajs/react';

export default function Home({ tenantName, branding, posts }) {
    return (
        <BlogLayout branding={branding}>
            <Head title={tenantName} />

            <p className="text-sm font-medium text-slate-500">Latest writing</p>
            <h1 className="mt-1 text-3xl font-semibold tracking-tight text-slate-900 sm:text-4xl">
                {tenantName}
            </h1>

            {posts.length === 0 ? (
                <div className="mt-8">
                    <EmptyState title="No published posts yet">
                        New articles will appear here after they are published.
                    </EmptyState>
                </div>
            ) : (
                <div className="mt-8 space-y-6">
                    {posts.map((post) => (
                        <article key={post.slug} className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                            {post.cover_url && (
                                <img src={post.cover_url} alt="" className="h-48 w-full object-cover" />
                            )}
                            <div className="p-6">
                                <h2 className="text-xl font-semibold tracking-tight text-slate-900">
                                    <Link href={route('blog.show', post.slug)} className="hover:underline">
                                        {post.title}
                                    </Link>
                                </h2>
                                {post.published_at && (
                                    <p className="mt-1 text-sm text-slate-500">{post.published_at}</p>
                                )}
                                <p className="mt-3 text-slate-700">{post.excerpt}</p>
                            </div>
                        </article>
                    ))}
                </div>
            )}
        </BlogLayout>
    );
}
