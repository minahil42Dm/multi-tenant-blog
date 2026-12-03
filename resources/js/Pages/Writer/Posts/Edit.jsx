import WriterLayout from '@/Layouts/WriterLayout';
import { Head } from '@inertiajs/react';
import Form from './Form';

export default function Edit({ post }) {
    return (
        <WriterLayout
            header={
                <h1 className="text-xl font-semibold text-slate-900">Edit post</h1>
            }
        >
            <Head title="Edit post" />

            <div className="py-8">
                <div className="mx-auto max-w-3xl sm:px-6 lg:px-8">
                    <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <Form post={post} />
                    </div>
                </div>
            </div>
        </WriterLayout>
    );
}
