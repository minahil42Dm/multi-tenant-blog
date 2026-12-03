import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const STEPS = [
    { number: 1, title: 'Details', fields: ['name', 'tenant_id'] },
    { number: 2, title: 'Domain', fields: ['subdomain', 'custom_domain', 'primary_domain'] },
    {
        number: 3,
        title: 'First admin',
        fields: ['admin_name', 'admin_email'],
    },
    { number: 4, title: 'Branding', fields: ['app_name', 'brand_color', 'accent_color', 'logo'] },
    { number: 5, title: 'Review & create', fields: [] },
];

const REVIEW_STEP = 5;

const stepForField = (field) =>
    STEPS.find((step) =>
        step.fields.some((name) => field === name || field.startsWith(`${name}.`)),
    )?.number;

const toLabel = (value) =>
    value
        .toLowerCase()
        .replace(/[^a-z0-9-]+/g, '-')
        .replace(/-{2,}/g, '-')
        .replace(/^-+/, '');

const suggestId = (name, maxLength) =>
    name
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, maxLength)
        .replace(/-+$/g, '');

function dnsRecord(host, dns) {
    if (!host || !host.includes('.')) {
        return null;
    }

    if (host.split('.').length > 2) {
        return { type: 'CNAME', host, value: dns.cname_target };
    }

    if (dns.a_record) {
        return { type: 'A', host, value: dns.a_record };
    }

    return { type: 'ALIAS / ANAME', host, value: dns.cname_target };
}

const STEP_COPY = {
    1: 'Name the tenant and choose the ID that becomes its database. The ID cannot be changed later.',
    2: 'Choose at least one hostname. The primary domain is the login address.',
    3: 'The first account is the owner. The password is generated on the server, not typed here.',
    4: 'Optional. Empty fields use the platform defaults. The tenant admin can change these later.',
    5: 'Review every section. Nothing is created until you press Create tenant.',
};

function Progress({ current, reached, onSelect }) {
    return (
        <ol className="mb-6 grid grid-cols-1 gap-2 sm:grid-cols-5">
            {STEPS.map((step) => {
                const done = step.number < current;
                const active = step.number === current;
                const reachable = step.number <= reached;

                return (
                    <li key={step.number}>
                        <button
                            type="button"
                            disabled={!reachable}
                            onClick={() => onSelect(step.number)}
                            aria-current={active ? 'step' : undefined}
                            className={`flex min-h-10 w-full items-center gap-2 rounded-lg border px-3 py-2 text-left text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 ${
                                active
                                    ? 'border-slate-900 bg-slate-900 text-white'
                                    : done
                                      ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
                                      : 'border-slate-200 bg-white text-slate-500'
                            } disabled:cursor-not-allowed`}
                        >
                            <span
                                className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${
                                    active
                                        ? 'bg-white text-slate-900'
                                        : done
                                          ? 'bg-emerald-700 text-white'
                                          : 'bg-slate-100 text-slate-600'
                                }`}
                            >
                                {step.number}
                            </span>
                            <span className="truncate">{step.title}</span>
                        </button>
                    </li>
                );
            })}
        </ol>
    );
}

function ColorField({ id, label, value, fallback, error, onChange }) {
    return (
        <div>
            <InputLabel htmlFor={id} value={label} />
            <div className="mt-1 flex items-center gap-3">
                <input
                    id={id}
                    type="color"
                    className="h-10 w-16 rounded-lg border border-slate-300"
                    value={value || fallback}
                    onChange={(event) => onChange(event.target.value)}
                />
                <span className="font-mono text-sm text-slate-700">{value || fallback}</span>
                {value ? (
                    <button
                        type="button"
                        onClick={() => onChange('')}
                        className="text-sm font-medium text-slate-700 underline"
                    >
                        Use default
                    </button>
                ) : (
                    <span className="text-xs text-gray-500">Default</span>
                )}
            </div>
            <InputError className="mt-2" message={error} />
        </div>
    );
}

function ReviewSection({ title, step, onEdit, children }) {
    return (
        <section className="rounded-xl border border-slate-200 p-4">
            <div className="mb-3 flex items-center justify-between gap-3">
                <h3 className="text-sm font-semibold text-slate-900">{title}</h3>
                <button
                    type="button"
                    onClick={() => onEdit(step)}
                    className="text-sm font-medium text-slate-700 underline"
                >
                    Edit
                </button>
            </div>
            <dl className="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">{children}</dl>
        </section>
    );
}

function ReviewItem({ label, children }) {
    return (
        <>
            <dt className="text-slate-500">{label}</dt>
            <dd className="break-words text-slate-900 sm:col-span-2">{children}</dd>
        </>
    );
}

export default function Create({ platformDomain, dns, tenantIdMaxLength, reservedNames, brandingDefaults, draft = null }) {
    const restored = draft?.fields ?? {};
    const [step, setStep] = useState(draft?.step ?? 1);
    const [reached, setReached] = useState(draft?.reached ?? 1);
    const [idEdited, setIdEdited] = useState(Boolean(restored.tenant_id));
    const [subdomainEdited, setSubdomainEdited] = useState(
        Boolean(restored.subdomain) && restored.subdomain !== restored.tenant_id,
    );
    const [useSubdomain, setUseSubdomain] = useState(
        restored.subdomain === undefined ? true : restored.subdomain !== '',
    );
    const [useCustomDomain, setUseCustomDomain] = useState(Boolean(restored.custom_domain));
    const [accepted, setAccepted] = useState({});
    const [logoPreview, setLogoPreview] = useState(null);
    const { data, setData, post, processing, errors, clearErrors, transform } = useForm({
        name: restored.name ?? '',
        tenant_id: restored.tenant_id ?? '',
        subdomain: restored.subdomain ?? '',
        custom_domain: restored.custom_domain ?? '',
        primary_domain: restored.primary_domain ?? '',
        admin_name: restored.admin_name ?? '',
        admin_email: restored.admin_email ?? '',
        app_name: restored.app_name ?? '',
        brand_color: restored.brand_color ?? '',
        accent_color: restored.accent_color ?? '',
        logo: null,
    });

    useEffect(() => {
        if (!(data.logo instanceof File)) {
            setLogoPreview(null);

            return undefined;
        }

        const url = URL.createObjectURL(data.logo);
        setLogoPreview(url);

        return () => URL.revokeObjectURL(url);
    }, [data.logo]);

    const subdomainHost = useSubdomain && data.subdomain ? `${data.subdomain}.${platformDomain}` : '';
    const customHost = useCustomDomain ? data.custom_domain.trim().toLowerCase().replace(/\.$/, '') : '';
    const primaryHost = data.primary_domain === 'custom' ? customHost : data.primary_domain === 'subdomain' ? subdomainHost : '';
    const record = dnsRecord(customHost, dns);
    const idIsReserved = reservedNames.includes(data.tenant_id);

    const withId = (current, id) => ({
        ...current,
        tenant_id: id,
        subdomain: subdomainEdited ? current.subdomain : id,
    });

    const changeName = (name) =>
        setData((current) =>
            idEdited ? { ...current, name } : withId({ ...current, name }, suggestId(name, tenantIdMaxLength)),
        );

    const changeId = (value) => {
        const id = toLabel(value).slice(0, tenantIdMaxLength);
        setIdEdited(id !== '');
        setData((current) => withId(current, id));
    };

    const changeSubdomain = (value) => {
        const label = toLabel(value).slice(0, 63);
        setSubdomainEdited(label !== '');
        setData('subdomain', label);
    };

    const followTenantId = () => {
        setSubdomainEdited(false);
        setData('subdomain', data.tenant_id);
    };

    const toggleDomain = (kind, enabled) => {
        if (kind === 'subdomain') {
            setUseSubdomain(enabled);
        } else {
            setUseCustomDomain(enabled);
        }

        if (!enabled && data.primary_domain === kind) {
            setData('primary_domain', '');
        }
    };

    const snapshot = (number, source = data) => {
        const fields = STEPS.find((item) => item.number === number)?.fields ?? [];
        const values = {};

        fields.forEach((field) => {
            if (field === 'logo') {
                const file = source.logo;
                values.logo = file instanceof File ? `${file.name}:${file.size}:${file.lastModified}` : '';
            } else {
                values[field] = source[field] ?? '';
            }
        });

        if (number === 2) {
            values.useSubdomain = useSubdomain;
            values.useCustomDomain = useCustomDomain;
        }

        return JSON.stringify(values);
    };

    const rememberStep = (number, source = data) => {
        setAccepted((current) => ({ ...current, [number]: snapshot(number, source) }));
    };

    const firstStaleBefore = (number) =>
        STEPS.find((item) => item.number < number && item.fields.length > 0 && accepted[item.number] !== snapshot(item.number))
            ?.number;

    const skipBranding = () => {
        const cleared = { ...data, app_name: '', brand_color: '', accent_color: '', logo: null };
        setData(cleared);
        rememberStep(4, cleared);
        clearErrors();
        setStep(REVIEW_STEP);
        setReached(REVIEW_STEP);
    };

    const goTo = (number) => {
        if (number <= step) {
            clearErrors();
            setStep(number);

            return;
        }

        const stale = firstStaleBefore(number);

        if (stale !== undefined && stale !== step) {
            clearErrors();
            setStep(stale);

            return;
        }

        if (accepted[step] !== snapshot(step)) {
            post(route('admin.tenants.create.validate', step), {
                forceFormData: true,
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    rememberStep(step);
                    const nextStep = Math.min(number, step + 1);
                    setStep(nextStep);
                    setReached((current) => Math.max(current, nextStep));
                },
            });

            return;
        }

        clearErrors();
        setStep(number);
    };

    transform((current) => ({
        ...current,
        subdomain: useSubdomain ? current.subdomain : '',
        custom_domain: useCustomDomain ? current.custom_domain : '',
    }));

    const next = (event) => {
        event.preventDefault();

        if (step === REVIEW_STEP) {
            post(route('admin.tenants.store'), {
                forceFormData: true,
                preserveScroll: true,
                onError: (failed) => {
                    const steps = Object.keys(failed)
                        .map(stepForField)
                        .filter(Boolean);

                    if (steps.length > 0) {
                        setStep(Math.min(...steps));
                    }
                },
            });

            return;
        }

        post(route('admin.tenants.create.validate', step), {
            forceFormData: true,
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                rememberStep(step);
                setStep(step + 1);
                setReached(Math.max(reached, step + 1));
            },
        });
    };

    return (
        <AuthenticatedLayout
            header={
                <h1 className="text-xl font-semibold text-slate-900">Create tenant</h1>
            }
        >
            <Head title="Create tenant" />

            <div className="py-12">
                <div className="mx-auto max-w-4xl sm:px-6 lg:px-8">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm sm:p-6">
                        <Progress current={step} reached={reached} onSelect={goTo} />
                        <p className="mb-6 text-sm text-slate-600">{STEP_COPY[step]}</p>

                        {errors.provisioning && (
                            <p role="alert" className="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                                {errors.provisioning}
                            </p>
                        )}

                        <form onSubmit={next} className="space-y-6">
                            {step === 1 && (
                                <>
                                    <div>
                                        <InputLabel htmlFor="name" value="Tenant name" />
                                        <TextInput
                                            id="name"
                                            className="mt-1 block w-full"
                                            value={data.name}
                                            maxLength={255}
                                            onChange={(event) => changeName(event.target.value)}
                                            isFocused
                                        />
                                        <p className="mt-1 text-xs text-gray-500">
                                            Shown on the tenant&apos;s public blog unless you set an app name under Branding.
                                        </p>
                                        <InputError className="mt-2" message={errors.name} />
                                    </div>

                                    <div>
                                        <InputLabel htmlFor="tenant_id" value="Tenant ID" />
                                        <TextInput
                                            id="tenant_id"
                                            className="mt-1 block w-full font-mono"
                                            value={data.tenant_id}
                                            maxLength={tenantIdMaxLength}
                                            autoComplete="off"
                                            spellCheck={false}
                                            onChange={(event) => changeId(event.target.value)}
                                        />
                                        <p className="mt-1 text-xs text-gray-500">
                                            Suggested from the name until you edit it. Lowercase letters, numbers and
                                            dashes, up to {tenantIdMaxLength} characters.
                                        </p>
                                        <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                            The tenant ID becomes this tenant&apos;s database name (
                                            <span className="font-mono">tenant{data.tenant_id || '{id}'}</span>) and
                                            storage folder. It cannot be changed after the tenant is created.
                                        </div>
                                        {idIsReserved && (
                                            <p className="mt-2 text-sm text-red-600">
                                                &quot;{data.tenant_id}&quot; is reserved by the platform.
                                            </p>
                                        )}
                                        <InputError className="mt-2" message={errors.tenant_id} />
                                    </div>
                                </>
                            )}

                            {step === 2 && (
                                <>
                                    <fieldset className="rounded-xl border border-slate-200 p-4">
                                        <label className="flex items-center gap-2 text-sm font-medium text-gray-900">
                                            <input
                                                type="checkbox"
                                                className="rounded border-slate-300 text-slate-900 focus:ring-slate-900"
                                                checked={useSubdomain}
                                                onChange={(event) => toggleDomain('subdomain', event.target.checked)}
                                            />
                                            Platform subdomain
                                        </label>
                                        {useSubdomain && (
                                            <div className="mt-3">
                                                <InputLabel htmlFor="subdomain" value="Subdomain" />
                                                <div className="mt-1 flex items-stretch">
                                                    <TextInput
                                                        id="subdomain"
                                                        className="block w-full rounded-r-none font-mono"
                                                        value={data.subdomain}
                                                        maxLength={63}
                                                        autoComplete="off"
                                                        spellCheck={false}
                                                        onChange={(event) => changeSubdomain(event.target.value)}
                                                    />
                                                    <span className="inline-flex items-center rounded-r-lg border border-l-0 border-slate-300 bg-slate-50 px-3 font-mono text-sm text-slate-600">
                                                        .{platformDomain}
                                                    </span>
                                                </div>
                                                <p className="mt-1 text-xs text-gray-500">
                                                    {subdomainEdited ? (
                                                        <>
                                                            Edited manually.{' '}
                                                            <button
                                                                type="button"
                                                                onClick={followTenantId}
                                                                className="font-medium text-slate-700 underline"
                                                            >
                                                                Use the tenant ID
                                                            </button>
                                                        </>
                                                    ) : (
                                                        'Follows the tenant ID until you edit it.'
                                                    )}
                                                </p>
                                                <InputError className="mt-2" message={errors.subdomain} />
                                            </div>
                                        )}
                                    </fieldset>

                                    <fieldset className="rounded-xl border border-slate-200 p-4">
                                        <label className="flex items-center gap-2 text-sm font-medium text-gray-900">
                                            <input
                                                type="checkbox"
                                                className="rounded border-slate-300 text-slate-900 focus:ring-slate-900"
                                                checked={useCustomDomain}
                                                onChange={(event) => toggleDomain('custom', event.target.checked)}
                                            />
                                            Custom domain
                                        </label>
                                        {useCustomDomain && (
                                            <div className="mt-3 space-y-3">
                                                <div>
                                                    <InputLabel htmlFor="custom_domain" value="Domain" />
                                                    <TextInput
                                                        id="custom_domain"
                                                        className="mt-1 block w-full font-mono"
                                                        value={data.custom_domain}
                                                        maxLength={253}
                                                        placeholder="blog.acme.com"
                                                        autoComplete="off"
                                                        spellCheck={false}
                                                        onChange={(event) => setData('custom_domain', event.target.value)}
                                                    />
                                                    <InputError className="mt-2" message={errors.custom_domain} />
                                                </div>
                                                {record && (
                                                    <div className="overflow-x-auto rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
                                                        <p className="font-medium text-gray-900">
                                                            Required DNS record (at the domain&apos;s DNS provider)
                                                        </p>
                                                        <table className="mt-2 w-full text-left font-mono">
                                                            <thead className="text-gray-500">
                                                                <tr>
                                                                    <th className="pr-4 font-normal">Type</th>
                                                                    <th className="pr-4 font-normal">Name</th>
                                                                    <th className="font-normal">Value</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <tr>
                                                                    <td className="pr-4">{record.type}</td>
                                                                    <td className="break-all pr-4">{record.host}</td>
                                                                    <td className="break-all">{record.value}</td>
                                                                </tr>
                                                            </tbody>
                                                        </table>
                                                        {record.type === 'ALIAS / ANAME' && (
                                                            <p className="mt-2">
                                                                Root domains cannot use a CNAME record. Use your
                                                                provider&apos;s ALIAS, ANAME or CNAME-flattening
                                                                record, or use a subdomain such as blog.{customHost}.
                                                            </p>
                                                        )}
                                                        <p className="mt-2">
                                                            DNS changes can take from a few minutes up to 48 hours to
                                                            propagate. The domain is saved now and starts serving the
                                                            blog once it resolves to the platform.
                                                        </p>
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </fieldset>

                                    <fieldset>
                                        <legend className="text-sm font-medium text-gray-700">Primary domain</legend>
                                        <p className="mt-1 text-xs text-gray-500">
                                            Used for the login URL and links to the tenant.
                                        </p>
                                        <div className="mt-2 space-y-2">
                                            {[
                                                ['subdomain', useSubdomain, subdomainHost],
                                                ['custom', useCustomDomain, customHost],
                                            ]
                                                .filter(([, enabled]) => enabled)
                                                .map(([kind, , host]) => (
                                                    <label key={kind} className="flex items-center gap-2 text-sm text-gray-800">
                                                        <input
                                                            type="radio"
                                                            name="primary_domain"
                                                            value={kind}
                                                            className="border-slate-300 text-slate-900 focus:ring-slate-900"
                                                            checked={data.primary_domain === kind}
                                                            onChange={() => setData('primary_domain', kind)}
                                                        />
                                                        <span className="font-mono">
                                                            {host || (kind === 'custom' ? 'custom domain' : 'platform subdomain')}
                                                        </span>
                                                    </label>
                                                ))}
                                        </div>
                                        <InputError className="mt-2" message={errors.primary_domain} />
                                    </fieldset>
                                </>
                            )}

                            {step === 3 && (
                                <>
                                    <p className="text-sm text-gray-600">
                                        This account becomes the tenant admin and signs in at{' '}
                                        <span className="font-mono">{primaryHost || 'the primary domain'}/login</span>.
                                    </p>
                                    <div>
                                        <InputLabel htmlFor="admin_name" value="Name" />
                                        <TextInput
                                            id="admin_name"
                                            className="mt-1 block w-full"
                                            value={data.admin_name}
                                            maxLength={255}
                                            autoComplete="off"
                                            onChange={(event) => setData('admin_name', event.target.value)}
                                            isFocused
                                        />
                                        <InputError className="mt-2" message={errors.admin_name} />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="admin_email" value="Email" />
                                        <TextInput
                                            id="admin_email"
                                            type="email"
                                            className="mt-1 block w-full"
                                            value={data.admin_email}
                                            autoComplete="off"
                                            onChange={(event) => setData('admin_email', event.target.value)}
                                        />
                                        <InputError className="mt-2" message={errors.admin_email} />
                                    </div>
                                    <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                                        A strong password is generated automatically when the tenant is created.
                                        This account becomes the tenant&apos;s owner. After creation, reveal the
                                        password from the first admin credentials card on the tenant page; it is
                                        kept there, encrypted, until the owner changes it.
                                    </div>
                                </>
                            )}

                            {step === 4 && (
                                <>
                                    <p className="text-sm text-gray-600">
                                        Optional. Anything left empty uses the platform defaults, and the tenant
                                        admin can change branding later.
                                    </p>
                                    <div>
                                        <InputLabel htmlFor="app_name" value="App name (optional)" />
                                        <TextInput
                                            id="app_name"
                                            className="mt-1 block w-full"
                                            value={data.app_name}
                                            maxLength={255}
                                            placeholder={data.name}
                                            onChange={(event) => setData('app_name', event.target.value)}
                                        />
                                        <p className="mt-1 text-xs text-gray-500">
                                            Shown on the blog instead of the tenant name.
                                        </p>
                                        <InputError className="mt-2" message={errors.app_name} />
                                    </div>

                                    <div className="grid gap-6 sm:grid-cols-2">
                                        <ColorField
                                            id="brand_color"
                                            label="Primary color"
                                            value={data.brand_color}
                                            fallback={brandingDefaults.brand_color}
                                            error={errors.brand_color}
                                            onChange={(value) => setData('brand_color', value)}
                                        />
                                        <ColorField
                                            id="accent_color"
                                            label="Accent color"
                                            value={data.accent_color}
                                            fallback={brandingDefaults.accent_color}
                                            error={errors.accent_color}
                                            onChange={(value) => setData('accent_color', value)}
                                        />
                                    </div>

                                    <div>
                                        <InputLabel htmlFor="logo" value="Logo (optional)" />
                                        <input
                                            id="logo"
                                            type="file"
                                            accept="image/png,image/jpeg,image/webp"
                                            className="mt-1 block w-full text-sm text-gray-700"
                                            onChange={(event) =>
                                                setData('logo', event.target.files[0] ?? null)
                                            }
                                        />
                                        {logoPreview && (
                                            <img
                                                src={logoPreview}
                                                alt="Selected logo preview"
                                                className="mt-3 h-16 w-16 rounded border border-gray-200 bg-white object-contain"
                                            />
                                        )}
                                        <p className="mt-1 text-xs text-gray-500">
                                            {data.logo ? (
                                                <>
                                                    Selected: {data.logo.name}{' '}
                                                    <button
                                                        type="button"
                                                        onClick={() => setData('logo', null)}
                                                        className="font-medium text-slate-700 underline"
                                                    >
                                                        Remove
                                                    </button>
                                                </>
                                            ) : (
                                                'JPG, PNG or WebP, up to 2 MB and 4096×4096 pixels.'
                                            )}
                                        </p>
                                        <InputError className="mt-2" message={errors.logo} />
                                    </div>
                                </>
                            )}

                            {step === REVIEW_STEP && (
                                <div className="space-y-4">
                                    <p className="text-sm text-gray-600">
                                        Check everything before creating the tenant. Nothing is created until you
                                        press Create tenant.
                                    </p>

                                    <ReviewSection title="Details" step={1} onEdit={goTo}>
                                        <ReviewItem label="Tenant name">{data.name}</ReviewItem>
                                        <ReviewItem label="Tenant ID">
                                            <span className="font-mono">{data.tenant_id}</span>
                                            <span className="block text-xs text-gray-500">
                                                Permanent. Database <span className="font-mono">tenant{data.tenant_id}</span>.
                                            </span>
                                        </ReviewItem>
                                    </ReviewSection>

                                    <ReviewSection title="Domain" step={2} onEdit={goTo}>
                                        {subdomainHost && (
                                            <ReviewItem label="Platform subdomain">
                                                <span className="font-mono">{subdomainHost}</span>
                                            </ReviewItem>
                                        )}
                                        {customHost && (
                                            <ReviewItem label="Custom domain">
                                                <span className="font-mono">{customHost}</span>
                                                {record && (
                                                    <span className="block text-xs text-gray-500">
                                                        Needs {record.type} record → {record.value}
                                                    </span>
                                                )}
                                            </ReviewItem>
                                        )}
                                        <ReviewItem label="Primary domain">
                                            <span className="font-mono">{primaryHost}</span>
                                        </ReviewItem>
                                    </ReviewSection>

                                    <ReviewSection title="First admin" step={3} onEdit={goTo}>
                                        <ReviewItem label="Name">{data.admin_name}</ReviewItem>
                                        <ReviewItem label="Email">{data.admin_email}</ReviewItem>
                                        <ReviewItem label="Login URL">
                                            <span className="font-mono">{primaryHost}/login</span>
                                        </ReviewItem>
                                        <ReviewItem label="Password">
                                            Generated automatically (tenant owner)
                                        </ReviewItem>
                                    </ReviewSection>

                                    <ReviewSection title="Branding" step={4} onEdit={goTo}>
                                        <ReviewItem label="App name">
                                            {data.app_name || `${data.name} (tenant name)`}
                                        </ReviewItem>
                                        {[
                                            ['Primary color', data.brand_color, brandingDefaults.brand_color],
                                            ['Accent color', data.accent_color, brandingDefaults.accent_color],
                                        ].map(([label, value, fallback]) => (
                                            <ReviewItem key={label} label={label}>
                                                <span className="inline-flex items-center gap-2">
                                                    <span
                                                        className="inline-block h-4 w-4 rounded border border-gray-300"
                                                        style={{ backgroundColor: value || fallback }}
                                                    />
                                                    <span className="font-mono">{value || fallback}</span>
                                                    {!value && <span className="text-gray-500">(default)</span>}
                                                </span>
                                            </ReviewItem>
                                        ))}
                                        <ReviewItem label="Logo">
                                            {logoPreview ? (
                                                <span className="inline-flex items-center gap-3">
                                                    <img
                                                        src={logoPreview}
                                                        alt="Selected logo preview"
                                                        className="h-12 w-12 rounded border border-gray-200 bg-white object-contain"
                                                    />
                                                    {data.logo.name}
                                                </span>
                                            ) : (
                                                'None'
                                            )}
                                        </ReviewItem>
                                    </ReviewSection>
                                </div>
                            )}

                            <div className="flex flex-col-reverse gap-3 border-t border-slate-200 pt-6 sm:flex-row sm:items-center sm:justify-between">
                                {step > 1 ? (
                                    <SecondaryButton onClick={() => goTo(step - 1)} disabled={processing}>
                                        Back
                                    </SecondaryButton>
                                ) : (
                                    <Link
                                        href={route('admin.tenants.index')}
                                        className="text-sm text-gray-600 underline hover:text-gray-900"
                                    >
                                        Cancel
                                    </Link>
                                )}
                                <div className="flex items-center gap-3">
                                    {step === 4 && (
                                        <SecondaryButton onClick={skipBranding} disabled={processing}>
                                            Skip branding
                                        </SecondaryButton>
                                    )}
                                    <PrimaryButton disabled={processing}>
                                        {step === REVIEW_STEP
                                            ? processing
                                                ? 'Creating tenant…'
                                                : 'Create tenant'
                                            : processing
                                              ? 'Checking…'
                                              : 'Next'}
                                    </PrimaryButton>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
