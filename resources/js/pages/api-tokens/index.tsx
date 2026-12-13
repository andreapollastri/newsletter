import { router, useForm } from '@inertiajs/react';
import { Check, Copy, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Confirm } from '@/components/confirm';
import { EmptyRow } from '@/components/data-table';
import { DateTime } from '@/components/date-time';
import { Field } from '@/components/field';
import { Page } from '@/components/page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { msg, t } from '@/lib/i18n';

interface Token {
    id: number;
    name: string;
    abilities: string[];
    last_used_at: string | null;
    expires_at: string | null;
    created_at: string | null;
}

const abilities: Array<[string, string, string]> = [
    ['api', 'REST API', msg('Access to /api/* endpoints.')],
    ['mcp', 'MCP', msg('Access to the HTTP MCP endpoint (AI integrations).')],
    ['mcp:read', msg('MCP (read only)'), msg('The MCP endpoint to read only: reports, messages and segments. Nothing is created or changed.')],
];

/** What a token may do, as its badge says it. */
const abilityLabel = (ability: string): string => (ability === '*' ? t('everything') : t(abilities.find(([value]) => value === ability)?.[1] ?? ability.toUpperCase()));

/** The command that adds the server to Claude Code; the token takes the place of <token>. */
const claudeCode = (url: string): string => `claude mcp add --transport http newsletter ${url} --header "Authorization: Bearer <token>"`;

function CopyButton({ value }: { value: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <Button
            type="button"
            variant="outline"
            size="icon"
            aria-label={t('Copy')}
            onClick={() => {
                void navigator.clipboard?.writeText(value).then(() => {
                    setCopied(true);
                    setTimeout(() => setCopied(false), 1500);
                });
            }}
        >
            {copied ? <Check className="size-4" /> : <Copy className="size-4" />}
        </Button>
    );
}

export default function ApiTokens({ tokens, newToken, docsUrl, mcpUrl }: { tokens: Token[]; newToken: string | null; docsUrl: string; mcpUrl: string | null }) {
    const [creating, setCreating] = useState(false);
    const [revoking, setRevoking] = useState<Token | null>(null);
    const [revealed, setRevealed] = useState<string | null>(newToken);
    const form = useForm<{ name: string; abilities: string[] }>({ name: '', abilities: ['api'] });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/api-tokens', {
            preserveScroll: true,
            onSuccess: (page) => {
                setCreating(false);
                form.reset();
                setRevealed((page.props as unknown as { newToken: string | null }).newToken);
            },
        });
    };

    return (
        <Page
            title={t('API tokens')}
            description={t('Use these tokens in the Authorization header as Bearer tokens when calling the REST API.')}
            actions={
                <Button onClick={() => setCreating(true)}>
                    <Plus className="size-4" />
                    {t('Create API token')}
                </Button>
            }
        >
            <div className="grid gap-4 md:grid-cols-2">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('API documentation')}</CardTitle>
                        <CardDescription>{t('Every endpoint, with examples you can run.')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <a href={docsUrl} target="_blank" rel="noopener noreferrer" className="font-mono text-sm underline underline-offset-4">
                            {docsUrl}
                        </a>
                    </CardContent>
                </Card>
                {mcpUrl && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('MCP server')}</CardTitle>
                            <CardDescription>{t('Connect an AI assistant with a token that has the MCP permission.')}</CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-2">
                            <div className="flex items-center gap-2">
                                <Input readOnly value={mcpUrl} className="font-mono text-xs" aria-label={t('MCP server')} />
                                <CopyButton value={mcpUrl} />
                            </div>
                            <div className="flex items-center gap-2">
                                <Input readOnly value={claudeCode(mcpUrl)} className="font-mono text-xs" aria-label="Claude Code" onFocus={(event) => event.target.select()} />
                                <CopyButton value={claudeCode(mcpUrl)} />
                            </div>
                        </CardContent>
                    </Card>
                )}
            </div>

            <Card className="overflow-hidden py-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Name')}</TableHead>
                            <TableHead>{t('Permissions')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('Last used')}</TableHead>
                            <TableHead className="hidden md:table-cell">{t('Created')}</TableHead>
                            <TableHead className="w-24" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {tokens.length === 0 && <EmptyRow colSpan={5} title={t('No tokens yet')} description={t('Create a token to call the API or to connect an AI assistant.')} />}
                        {tokens.map((token) => (
                            <TableRow key={token.id}>
                                <TableCell className="font-medium">{token.name}</TableCell>
                                <TableCell>
                                    <div className="flex flex-wrap gap-1">
                                        {token.abilities.map((ability) => (
                                            <Badge key={ability} variant="secondary">
                                                {abilityLabel(ability)}
                                            </Badge>
                                        ))}
                                    </div>
                                </TableCell>
                                <TableCell className="hidden text-muted-foreground md:table-cell">{token.last_used_at ? <DateTime value={token.last_used_at} relative /> : t('never')}</TableCell>
                                <TableCell className="hidden text-muted-foreground md:table-cell">
                                    <DateTime value={token.created_at} />
                                </TableCell>
                                <TableCell className="text-right">
                                    <Button variant="ghost" size="sm" className="text-destructive" onClick={() => setRevoking(token)}>
                                        {t('Revoke')}
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Card>

            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent>
                    <form onSubmit={submit} className="grid gap-5">
                        <DialogHeader>
                            <DialogTitle>{t('Create API token')}</DialogTitle>
                            <DialogDescription>{t('The token acts with your permissions. It is shown once.')}</DialogDescription>
                        </DialogHeader>
                        <Field label={t('Name')} htmlFor="token-name" error={form.errors.name}>
                            <Input id="token-name" autoFocus required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                        </Field>
                        <Field label={t('Permissions')} error={form.errors.abilities}>
                            <div className="grid gap-3">
                                {abilities.filter(([value]) => mcpUrl !== null || !value.startsWith('mcp')).map(([value, label, hint]) => (
                                    <div key={value} className="flex items-start gap-3">
                                        <Checkbox
                                            id={`ability-${value}`}
                                            checked={form.data.abilities.includes(value)}
                                            onCheckedChange={(checked) => form.setData('abilities', checked === true ? [...form.data.abilities, value] : form.data.abilities.filter((ability) => ability !== value))}
                                        />
                                        <div className="grid gap-0.5">
                                            <Label htmlFor={`ability-${value}`}>{t(label)}</Label>
                                            <p className="text-xs text-muted-foreground">{t(hint)}</p>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </Field>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setCreating(false)}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {t('Create')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={revealed !== null} onOpenChange={(open) => !open && setRevealed(null)}>
                <DialogContent onInteractOutside={(event) => event.preventDefault()}>
                    <DialogHeader>
                        <DialogTitle>{t('Your new token')}</DialogTitle>
                        <DialogDescription>{t('Copy this token now and store it somewhere safe. You will not be able to see it again.')}</DialogDescription>
                    </DialogHeader>
                    <div className="flex items-center gap-2">
                        <Input readOnly value={revealed ?? ''} className="font-mono text-xs" aria-label={t('Your new token')} onFocus={(event) => event.target.select()} />
                        <CopyButton value={revealed ?? ''} />
                    </div>
                    <DialogFooter>
                        <Button onClick={() => setRevealed(null)}>{t('Done')}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Confirm
                open={revoking !== null}
                onOpenChange={(open) => !open && setRevoking(null)}
                title={t('Revoke token')}
                description={t('This token will stop working immediately.')}
                confirmLabel={t('Revoke')}
                destructive
                onConfirm={() => revoking && router.delete(`/api-tokens/${revoking.id}`, { preserveScroll: true, onFinish: () => setRevoking(null) })}
            />
        </Page>
    );
}
