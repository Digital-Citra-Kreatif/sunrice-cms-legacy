import * as React from 'react';
import { Link, router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { CollapsibleCard } from '@/components/app/collapsible-card';

export interface UserSecurity {
    locked: { at: string; by: string | null; reason: string | null } | null;
    password_lock_minutes: number;
    signed_out_at: string | null;
    tokens: number;
    last_login: { at: string | null; ip: string | null } | null;
    events: { id: number; at: string | null; action: string; note: string | null; ip: string | null; by: string | null }[];
}

const formatDate = (iso: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '');

/**
 * Users → a user → Security: the account's lock state and latest security
 * events, and what to do when it may be in the wrong hands.
 */
export function UserSecurityCard({ name, isSelf, security, url, logUrl }: { name: string; isSelf: boolean; security: UserSecurity; url: string; logUrl: string }) {
    const [locking, setLocking] = React.useState(false);
    const [reason, setReason] = React.useState('');
    const [processing, setProcessing] = React.useState(false);
    const done = { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) };

    const signOut = () =>
        window.confirm(isSelf ? 'Sign out on all your other devices?' : `Sign ${name} out on every device? They can log in again with their password.`)
        && router.post(`${url}/sign-out`, {}, done);
    const revoke = () =>
        window.confirm(`Revoke ${security.tokens === 1 ? 'the AI access token' : `all ${security.tokens} AI access tokens`} of ${isSelf ? 'your account' : name}? AI agents using ${security.tokens === 1 ? 'it' : 'them'} stop working.`)
        && router.post(`${url}/revoke-tokens`, {}, done);
    const lock = () => router.post(`${url}/lock`, { reason }, { ...done, onSuccess: () => { setLocking(false); setReason(''); } });
    const unlock = () => router.delete(`${url}/lock`, done);

    const locked = security.locked;
    const passwordLocked = security.password_lock_minutes > 0;

    return (
        <CollapsibleCard
            title="Security"
            description="If this account may be in the wrong hands: end its sessions, revoke its AI tokens or lock it."
            storageKey="user:security"
            contentClassName="flex flex-col gap-4"
        >
            {locked && (
                <div className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
                    <p className="font-medium text-destructive">Locked {formatDate(locked.at)}{locked.by ? ` by ${locked.by}` : ''}</p>
                    {locked.reason && <p className="text-muted-foreground">{locked.reason}</p>}
                    <p className="text-muted-foreground">This account can't log in, open the admin or use its AI tokens until it's unlocked.</p>
                </div>
            )}
            {!locked && passwordLocked && (
                <div className="rounded-md border p-3 text-sm">
                    <p className="font-medium">Locked after too many wrong passwords</p>
                    <p className="text-muted-foreground">It unlocks by itself in {security.password_lock_minutes} {security.password_lock_minutes === 1 ? 'minute' : 'minutes'}, or unlock it now.</p>
                </div>
            )}

            <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]">
                <dt className="text-muted-foreground">Last login</dt>
                <dd>{security.last_login ? `${formatDate(security.last_login.at)}${security.last_login.ip ? ` from ${security.last_login.ip}` : ''}` : 'No login recorded'}</dd>
                <dt className="text-muted-foreground">AI access tokens</dt>
                <dd>{security.tokens}</dd>
                {security.signed_out_at && (
                    <>
                        <dt className="text-muted-foreground">Signed out everywhere</dt>
                        <dd>{formatDate(security.signed_out_at)}</dd>
                    </>
                )}
            </dl>

            <div className="flex flex-wrap gap-2">
                <Button type="button" variant="outline" disabled={processing} onClick={signOut}>{isSelf ? 'Sign out other devices' : 'Sign out everywhere'}</Button>
                <Button type="button" variant="outline" disabled={processing || security.tokens === 0} onClick={revoke}>Revoke AI tokens</Button>
                {(locked || passwordLocked) && <Button type="button" variant="outline" disabled={processing} onClick={unlock}>Unlock</Button>}
                {!locked && !isSelf && <Button type="button" variant="outline" className="text-destructive" disabled={processing} onClick={() => setLocking(true)}>Lock account</Button>}
            </div>

            <div className="flex flex-col gap-2">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="text-sm font-medium">Latest security events</h3>
                    <Link href={logUrl} className="text-sm text-muted-foreground underline-offset-4 hover:underline">See all in the activity log</Link>
                </div>
                {security.events.length === 0 && <p className="text-sm text-muted-foreground">None yet.</p>}
                {security.events.length > 0 && (
                    <ul className="divide-y rounded-md border text-sm">
                        {security.events.map((e) => (
                            <li key={e.id} className="flex flex-wrap items-baseline gap-x-2 px-3 py-2">
                                <Badge variant="secondary">{e.action}</Badge>
                                <span className="text-muted-foreground">{formatDate(e.at)}</span>
                                {(e.note || e.ip || e.by) && (
                                    <span className="text-muted-foreground">
                                        {[e.note, e.by ? `by ${e.by}` : null, e.ip ? `IP ${e.ip}` : null].filter(Boolean).join(' · ')}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Dialog open={locking} onOpenChange={(open) => !open && setLocking(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Lock {name}?</DialogTitle>
                        <DialogDescription>
                            They're signed out everywhere and can't log in, open the admin or use AI tokens until someone unlocks the account. Nothing is deleted.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="lock-reason">Reason (optional)</Label>
                        <Input id="lock-reason" value={reason} maxLength={250} placeholder="e.g. Password may have leaked" onChange={(e) => setReason(e.target.value)} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setLocking(false)}>Cancel</Button>
                        <Button type="button" variant="destructive" disabled={processing} onClick={lock}>Lock account</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </CollapsibleCard>
    );
}
