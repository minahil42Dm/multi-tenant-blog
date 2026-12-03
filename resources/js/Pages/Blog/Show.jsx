import BlogLayout from '@/Layouts/BlogLayout';
import { Head, Link } from '@inertiajs/react';

export default function Show({ tenantName, branding, post }) {
    return (
        <BlogLayout branding={branding}>
            <Head title={post.title} />

            <Link href={route('blog.home')} className="text-sm font-medium text-slate-700 underline">
                All posts
            </Link>

            <article className="mt-4 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                {post.cover_url ? (
                    <img src={post.cover_url} alt="" className="max-h-96 w-full object-cover" />
                ) : null}
                <div className="p-6 sm:p-8">
                    <p className="text-sm text-slate-500">{tenantName}</p>
                    <h1 className="mt-1 break-words text-3xl font-semibold tracking-tight text-slate-900">
                        {post.title}
                    </h1>
                    {post.published_at && (
                        <p className="mt-2 text-sm text-slate-500">{post.published_at}</p>
                    )}
                    <div className="mt-6 max-w-none whitespace-pre-wrap break-words text-base leading-7 text-slate-800">
                        {post.body}
                    </div>
                </div>
            </article>
        </BlogLayout>
    );
}
