import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import WriterLayout from '@/Layouts/WriterLayout';
import { Head, useForm } from '@inertiajs/react';

export default function Settings({ settings }) {
    const { data, setData, post, processing, errors } = useForm({
        app_name: settings.app_name ?? '',
        brand_color: settings.brand_color,
        accent_color: settings.accent_color,
        logo: null,
    });

    const submit = (event) => {
        event.preventDefault();
        post(route('tenant.admin.settings.update'), { forceFormData: true });
    };

    const colors = [
        ['brand_color', 'Primary color'],
        ['accent_color', 'Accent color'],
    ];

    return (
        <WriterLayout header={<h1 className="text-xl font-semibold text-slate-900">Settings</h1>}>
            <Head title="Settings" />
            <div className="py-8">
                <div className="mx-auto max-w-2xl px-4 sm:px-6">
                    <form onSubmit={submit} className="space-y-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <p className="text-sm text-slate-600">
                            These settings change how this tenant is presented. The tenant name, domains,
                            and the owner account stay on the platform.
                        </p>
                        <div>
                            <InputLabel htmlFor="app_name" value="App name" />
                            <TextInput
                                id="app_name"
                                className="mt-1 block w-full"
                                value={data.app_name}
                                maxLength={255}
                                onChange={(event) => setData('app_name', event.target.value)}
                            />
                            <p className="mt-1 text-sm text-slate-500">Leave this blank to show the tenant name.</p>
                            <InputError className="mt-2" message={errors.app_name} />
                        </div>
                        <div className="grid gap-6 sm:grid-cols-2">
                            {colors.map(([name, label]) => (
                                <div key={name}>
                                    <InputLabel htmlFor={name} value={label} />
                                    <div className="mt-1 flex items-center gap-3">
                                        <input
                                            type="color"
                                            aria-label={`${label} picker`}
                                            className="h-10 w-14 rounded-lg border border-slate-300"
                                            value={data[name]}
                                            onChange={(event) => setData(name, event.target.value)}
                                        />
                                        <TextInput
                                            id={name}
                                            className="block w-full font-mono"
                                            value={data[name]}
                                            maxLength={7}
                                            onChange={(event) => setData(name, event.target.value)}
                                        />
                                    </div>
                                    <InputError className="mt-2" message={errors[name]} />
                                </div>
                            ))}
                        </div>
                        <div>
                            <InputLabel htmlFor="logo" value="Logo" />
                            {settings.logo_url ? (
                                <img
                                    src={settings.logo_url}
                                    alt="Current logo"
                                    className="mt-2 h-16 w-16 rounded-lg border border-slate-200 bg-white object-contain"
                                />
                            ) : (
                                <p className="mt-2 text-sm text-slate-500">No logo uploaded yet.</p>
                            )}
                            <input
                                id="logo"
                                type="file"
                                accept="image/png,image/jpeg,image/webp"
                                className="mt-2 block w-full text-sm text-slate-700"
                                onChange={(event) => setData('logo', event.target.files[0] ?? null)}
                            />
                            <p className="mt-1 text-sm text-slate-500">JPG, PNG or WebP, up to 2 MB. Leave empty to keep the current logo.</p>
                            <InputError className="mt-2" message={errors.logo} />
                        </div>
                        <InputError message={errors.branding} />
                        <PrimaryButton disabled={processing}>
                            {processing ? 'Saving…' : 'Save settings'}
                        </PrimaryButton>
                    </form>
                </div>
            </div>
        </WriterLayout>
    );
}
