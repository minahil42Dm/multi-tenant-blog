import ConfirmDialog from '@/Components/ConfirmDialog';
import DangerButton from '@/Components/DangerButton';
import EmptyState from '@/Components/EmptyState';
import FlashMessages from '@/Components/FlashMessages';
import PrimaryButton from '@/Components/PrimaryButton';
import WriterLayout from '@/Layouts/WriterLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export default function Index({ posts }) {
    const area = usePage().props.auth.area;
    const [pending, setPending] = useState(null);
    const [deleting, setDeleting] = useState(false);

    const destroy = () => {
        if (!pending) {
            return;
        }

        setDeleting(true);
        router.delete(route(`${area}.posts.destroy`, pending.id), {
            onFinish: () => {
                setDeleting(false);
                setPending(null);
            },
        });
    };

    return (
        <WriterLayout
            header={
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">
                        Posts
                    </h2>
                    <Link href={route(`${area}.posts.create`)}>
                        <PrimaryButton>New post</PrimaryButton>
                    </Link>
                </div>
            }
        >
            <Head title="Posts" />

            <div className="py-8">
                <div className="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <FlashMessages />

                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                        {posts.length === 0 ? (
                            <div className="p-6">
                                <EmptyState
                                    title="No posts yet"
                                    action={
                                        <Link href={route(`${area}.posts.create`)}>
                                            <PrimaryButton>Write a post</PrimaryButton>
                                        </Link>
                                    }
                                >
                                    Drafts and published posts for this tenant will be listed here.
                                </EmptyState>
                            </div>
                        ) : (
                            <table className="min-w-full divide-y divide-gray-200">
                                <thead className="bg-gray-50">
                                    <tr>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-slate-500">
                                            Title
                                        </th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-slate-500">
                                            Status
                                        </th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-slate-500">
                                            Date
                                        </th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-slate-500">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200">
                                    {posts.map((post) => (
                                        <tr key={post.id}>
                                            <td className="px-6 py-4 text-sm text-gray-900">
                                                <div className="flex items-center gap-3">
                                                    {post.cover_url ? (
                                                        <img
                                                            src={post.cover_url}
                                                            alt=""
                                                            className="h-10 w-16 rounded object-cover"
                                                        />
                                                    ) : (
                                                        <span className="h-10 w-16 rounded bg-gray-100" />
                                                    )}
                                                    <span>{post.title}</span>
                                                </div>
                                            </td>
                                            <td className="px-6 py-4 text-sm text-gray-600">
                                                {post.status}
                                            </td>
                                            <td className="px-6 py-4 text-sm text-gray-600">
                                                {post.status === 'scheduled' &&
                                                post.published_at
                                                    ? `Scheduled ${post.published_at}`
                                                    : (post.published_at ?? '—')}
                                            </td>
                                            <td className="space-x-3 px-6 py-4 text-right text-sm">
                                                <Link
                                                    href={route(
                                                        `${area}.posts.show`,
                                                        post.id,
                                                    )}
                                                    className="text-gray-600 underline"
                                                >
                                                    View
                                                </Link>
                                                {post.can_manage && (
                                                    <>
                                                        <Link
                                                            href={route(
                                                                `${area}.posts.edit`,
                                                                post.id,
                                                            )}
                                                            className="text-gray-600 underline"
                                                        >
                                                            Edit
                                                        </Link>
                                                        <DangerButton
                                                            type="button"
                                                            onClick={() => setPending(post)}
                                                        >
                                                            Delete
                                                        </DangerButton>
                                                    </>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                </div>
            </div>
            <ConfirmDialog
                show={pending !== null}
                title={pending ? `Delete “${pending.title}”?` : 'Delete post?'}
                confirmLabel="Delete post"
                processing={deleting}
                onClose={() => setPending(null)}
                onConfirm={destroy}
            >
                This removes the post from the tenant. Published links to it will stop working.
            </ConfirmDialog>
        </WriterLayout>
    );
}
