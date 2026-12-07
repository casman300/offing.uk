import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import calendarRoutes from '@/routes/calendar';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { CalendarDays, Check, LogOut, X } from 'lucide-react';
import { FormEventHandler } from 'react';

type Level = 'partner' | 'full_read' | 'tagged_only';
type Status = 'offered' | 'accepted';

interface GivenShare {
    id: number;
    /** Their email until they accept, then their name. */
    to: string;
    level: Level;
    status: Status;
    person: string | null;
    since: string | null;
}

interface ReceivedShare {
    id: number;
    from: string;
    level: Level;
    status: Status;
    since: string | null;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Calendar', href: '/calendar' },
    { title: 'Sharing', href: '/calendar/sharing' },
];

/** What each level shows (spec §7). Shared calendars are read-only whatever the level. */
const HINTS: Record<Level, string> = {
    partner: 'Everything on your own calendars. Private events show as just “Busy” — or not at all if they’re also marked free.',
    full_read: 'Everything on your own calendars, apart from private events.',
    tagged_only: 'Only events you tag them in. Never private events.',
};

/** The same, from the recipient's side. */
const THEIR_HINTS: Record<Level, string> = {
    partner: 'everything on their own calendars. Private events show as just “Busy”.',
    full_read: 'everything on their own calendars, apart from private events.',
    tagged_only: 'only the events they tag you in.',
};

const LABELS: Record<Level, string> = { partner: 'Partner', full_read: 'Full read', tagged_only: 'Tagged only' };

const field =
    'border-input bg-background ring-offset-background focus-visible:ring-ring flex h-10 w-full rounded-md border px-3 text-base focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden md:text-sm';

const dateFmt = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
const since = (date: string | null) => (date ? dateFmt.format(new Date(`${date}T00:00:00Z`)) : '');

export default function Sharing({
    levels,
    given,
    received,
    crewmates,
    people,
}: {
    levels: { value: Level; label: string }[];
    given: GivenShare[];
    received: ReceivedShare[];
    crewmates: { id: number; name: string }[];
    people: { id: number; name: string }[];
}) {
    const { flash } = usePage<SharedData>().props;
    const { data, setData, post, processing, errors, reset } = useForm<{
        email: string;
        user_id: number | null;
        level: Level;
        person_id: number | null;
    }>({ email: '', user_id: null, level: 'full_read', person_id: null });

    const picked = crewmates.find((m) => m.id === data.user_id) ?? null;

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(calendarRoutes.sharing.store.url(), { preserveScroll: true, onSuccess: () => reset() });
    };

    const answer = (share: ReceivedShare, action: 'accept' | 'decline' | 'leave') => {
        if (action === 'leave' && !window.confirm(`Stop seeing ${share.from}’s calendar? They’d have to offer again.`)) return;
        router.post(calendarRoutes.sharing[action].url(share.id), {}, { preserveScroll: true });
    };

    const revoke = (share: GivenShare) => {
        const prompt = share.status === 'offered' ? `Withdraw the offer to ${share.to}?` : `Stop sharing your calendar with ${share.to}?`;
        if (window.confirm(prompt)) router.delete(calendarRoutes.sharing.revoke.url(share.id), { preserveScroll: true });
    };

    const offers = received.filter((s) => s.status === 'offered');
    const inForce = received.filter((s) => s.status === 'accepted');

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Sharing" />

            <div className="mx-auto w-full max-w-2xl space-y-8 p-4">
                <Heading
                    title="Sharing"
                    description="Let someone see your calendar — one way, read-only. Nothing is shared until they accept, and either of you can stop it at any time. Crews are separate: joining one never shares your calendar."
                />

                {flash.status && (
                    <div role="status" className="bg-accent text-accent-foreground rounded-lg px-4 py-3 text-sm">
                        {flash.status}
                    </div>
                )}

                {offers.length > 0 && (
                    <section className="space-y-3" aria-labelledby="offers">
                        <h2 id="offers" className="font-semibold">
                            Offered to you
                        </h2>
                        <ul className="space-y-3">
                            {offers.map((share) => (
                                <li key={share.id} className="bg-card space-y-3 rounded-xl border p-4">
                                    <p className="text-sm">
                                        <strong>{share.from}</strong> would like to share their calendar with you as{' '}
                                        <strong>{LABELS[share.level]}</strong>.
                                    </p>
                                    <p className="text-muted-foreground text-sm">You’d see {THEIR_HINTS[share.level]} Read-only.</p>
                                    <div className="flex gap-2">
                                        <Button size="sm" onClick={() => answer(share, 'accept')}>
                                            <Check /> Accept
                                        </Button>
                                        <Button size="sm" variant="outline" onClick={() => answer(share, 'decline')}>
                                            <X /> Decline
                                        </Button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="space-y-3" aria-labelledby="received">
                    <h2 id="received" className="font-semibold">
                        Shared with you
                    </h2>
                    {inForce.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Nobody’s sharing their calendar with you yet.</p>
                    ) : (
                        <ul className="space-y-2">
                            {inForce.map((share) => (
                                <li key={share.id} className="bg-card flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4">
                                    <div className="text-sm">
                                        <p className="font-medium">{share.from}</p>
                                        <p className="text-muted-foreground">
                                            {LABELS[share.level]} · since {since(share.since)}
                                        </p>
                                    </div>
                                    <Button size="sm" variant="outline" onClick={() => answer(share, 'leave')}>
                                        <LogOut /> Stop seeing it
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {inForce.length > 0 && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={calendarRoutes.index.url()}>
                                <CalendarDays /> See them on your calendar
                            </Link>
                        </Button>
                    )}
                </section>

                <section className="space-y-3" aria-labelledby="given">
                    <h2 id="given" className="font-semibold">
                        You share with
                    </h2>
                    {given.length === 0 ? (
                        <p className="text-muted-foreground text-sm">You’re not sharing your calendar with anyone.</p>
                    ) : (
                        <ul className="space-y-2">
                            {given.map((share) => (
                                <li key={share.id} className="bg-card flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4">
                                    <div className="text-sm">
                                        <p className="font-medium">
                                            {share.to}
                                            {share.person && share.person !== share.to && (
                                                <span className="text-muted-foreground font-normal"> ({share.person} in your People)</span>
                                            )}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {LABELS[share.level]} ·{' '}
                                            {share.status === 'offered'
                                                ? 'waiting for them to accept'
                                                : `sees your calendar since ${since(share.since)}`}
                                        </p>
                                    </div>
                                    <Button size="sm" variant="outline" onClick={() => revoke(share)}>
                                        <X /> {share.status === 'offered' ? 'Withdraw' : 'Stop sharing'}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <form onSubmit={submit} className="space-y-5 rounded-xl border border-dashed p-4">
                    <h2 className="font-semibold">Share my calendar</h2>

                    {crewmates.length > 0 && (
                        <div className="space-y-2">
                            <p className="text-sm font-medium">Your crewmates</p>
                            <div className="flex flex-wrap gap-1" role="group" aria-label="Crewmates">
                                {crewmates.map((mate) => (
                                    <button
                                        key={mate.id}
                                        type="button"
                                        aria-pressed={data.user_id === mate.id}
                                        onClick={() => setData((d) => ({ ...d, user_id: d.user_id === mate.id ? null : mate.id, email: '' }))}
                                        className="aria-pressed:bg-primary aria-pressed:text-primary-foreground rounded-full border px-3 py-1 text-sm"
                                    >
                                        {mate.name}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="email">{crewmates.length > 0 ? 'Or their email address' : 'Their email address'}</Label>
                        <Input
                            id="email"
                            type="email"
                            maxLength={255}
                            value={picked ? '' : data.email}
                            placeholder={picked ? `Sharing with ${picked.name}` : 'sam@example.com'}
                            onChange={(e) => setData((d) => ({ ...d, email: e.target.value, user_id: null }))}
                        />
                        <p className="text-muted-foreground text-xs">
                            If they’re on Offing they’ll get an email and can accept from this page. If not, the offer waits for them.
                        </p>
                        <InputError message={errors.email} />
                    </div>

                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">How much they see</legend>
                        {levels.map((level) => (
                            <label key={level.value} className="flex items-start gap-3 text-sm">
                                <input
                                    type="radio"
                                    name="level"
                                    className="mt-1"
                                    checked={data.level === level.value}
                                    onChange={() => setData('level', level.value)}
                                />
                                <span>
                                    <span className="block font-medium">{level.label}</span>
                                    <span className="text-muted-foreground block">{HINTS[level.value]}</span>
                                </span>
                            </label>
                        ))}
                        <InputError message={errors.level} />
                    </fieldset>

                    {people.length > 0 && (
                        <div className="grid gap-2">
                            <Label htmlFor="person_id">
                                Who they are in your People{' '}
                                <span className="text-muted-foreground font-normal">
                                    ({data.level === 'tagged_only' ? 'needed to tag them' : 'optional'})
                                </span>
                            </Label>
                            <select
                                id="person_id"
                                className={field}
                                value={data.person_id ?? ''}
                                onChange={(e) => setData('person_id', e.target.value ? Number(e.target.value) : null)}
                            >
                                <option value="">—</option>
                                {people.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </select>
                            <p className="text-muted-foreground text-xs">
                                When they accept, that person is linked to their account — so events you tag them in show up for them.
                            </p>
                            <InputError message={errors.person_id} />
                        </div>
                    )}

                    <Button type="submit" disabled={processing}>
                        Offer to share
                    </Button>
                </form>
            </div>
        </AppLayout>
    );
}
