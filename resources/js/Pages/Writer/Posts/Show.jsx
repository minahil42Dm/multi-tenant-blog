import ConfirmDialog from '@/Components/ConfirmDialog';
import DangerButton from '@/Components/DangerButton';
import FlashMessages from '@/Components/FlashMessages';
import WriterLayout from '@/Layouts/WriterLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export default function Show({ post }) {
    const area = usePage().props.auth.area;
    const [confirming, setConfirming] = useState(false);
    const [deleting, setDeleting] = useState(false);

    const destroy = () => {
        setDeleting(true);
        router.delete(route(`${area}.posts.destroy`, post.id), {
            onFinish: () => setDeleting(false),
        });
    };

    return (
        <WriterLayout
            header={
                <div className="flex items-center justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">
                        {post.title}
                    </h2>
                    {post.can_manage && (
                        <div className="space-x-3">
                            <Link
                                href={route(`${area}.posts.edit`, post.id)}
                                className="text-sm text-gray-600 underline"
                            >
                                Edit
                            </Link>
                            <DangerButton type="button" onClick={() => setConfirming(true)}>
                                Delete
                            </DangerButton>
                        </div>
                    )}
                </div>
            }
        >
            <Head title={post.title} />

            <div className="py-8">
                <div className="mx-auto max-w-3xl space-y-4 sm:px-6 lg:px-8">
                    <FlashMessages />

                    <div className="overflow-hidden rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        {post.cover_url && (
                            <img
                                src={post.cover_url}
                                alt=""
                                className="mb-4 max-h-80 w-full rounded object-cover"
                            />
                        )}
                        <p className="text-sm text-gray-500">
                            {post.status === 'scheduled' &&
                            post.published_at_label
                                ? `Scheduled for ${post.published_at_label}`
                                : post.status}
                            {post.status !== 'scheduled' &&
                            post.published_at_label
                                ? ` · ${post.published_at_label}`
                                : ''}
                            {post.author ? ` · ${post.author}` : ''}
                        </p>
                        <div className="mt-4 whitespace-pre-wrap break-words text-slate-900">
                            {post.body}
                        </div>
                    </div>
                </div>
            </div>
            <ConfirmDialog
                show={confirming}
                title={`Delete “${post.title}”?`}
                confirmLabel="Delete post"
                processing={deleting}
                onClose={() => setConfirming(false)}
                onConfirm={destroy}
            >
                This removes the post from the tenant. Published links to it will stop working.
            </ConfirmDialog>
        </WriterLayout>
    );
}
