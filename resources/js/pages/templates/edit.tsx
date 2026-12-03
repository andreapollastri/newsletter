import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, History, ImagePlus, Monitor, Smartphone, TriangleAlert } from 'lucide-react';
import { lazy, Suspense, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import type { InsertIntoEditor } from '@/components/code-editor';
import { EmailFrame } from '@/components/email-preview';
import { Field } from '@/components/field';
import { MediaPicker } from '@/components/media-picker';
import { Page } from '@/components/page';
import { VersionHistory } from '@/components/version-history';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useViewer } from '@/hooks/use-viewer';
import { msg, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

const CodeEditor = lazy(() => import('@/components/code-editor'));

/** Gmail clips messages above this size. */
const CLIP_BYTES = 102 * 1024;

function lint(html: string): string[] {
    const issues: string[] = [];

    if (!html.includes('{{body}}')) {
        issues.push(msg('The template has no {{body}}: the content of a message will be appended at the end.'));
    }
    if (!html.includes('{{unsubscribe_url}}')) {
        issues.push(msg('The template has no {{unsubscribe_url}}: recipients need a way to unsubscribe.'));
    }
    if (/<img(?![^>]*\balt=)[^>]*>/i.test(html)) {
        issues.push(msg('Some images have no alt text.'));
    }
    if (/(?:src|href)=["'](?!https?:|mailto:|tel:|#|\{\{|data:|cid:)[^"']+["']/i.test(html)) {
        issues.push(msg('Some links or images use a relative address: email clients need absolute ones.'));
    }
    if (new Blob([html]).size > CLIP_BYTES) {
        issues.push(msg('The template is larger than 102 KB: Gmail will clip the message.'));
    }

    return issues;
}

/** A picture as mail programs want it: absolute address, a description, fluid up to the width of the column. */
function imageTag(url: string, alt: string): string {
    const text = alt.trim().replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');

    return `<img src="${url}" alt="${text}" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0;">`;
}

export default function TemplateEdit({ template, sampleBody, sample, badge }: { template: { id: string | null; name: string; html_content: string }; sampleBody: string; sample: Record<string, string>; badge: string }) {
    const viewer = useViewer();
    const form = useForm({ name: template.name, html_content: template.html_content });
    const insert = useRef<InsertIntoEditor | null>(null);
    const [picking, setPicking] = useState(false);
    const [picture, setPicture] = useState<{ url: string; alt: string } | null>(null);
    const [device, setDevice] = useState('desktop');
    const [history, setHistory] = useState(false);
    const [preview, setPreview] = useState(template.html_content);
    const exists = template.id !== null;

    // The preview follows the editor half a second behind, so typing stays smooth.
    useEffect(() => {
        const timer = setTimeout(() => setPreview(form.data.html_content), 400);

        return () => clearTimeout(timer);
    }, [form.data.html_content]);

    const rendered = useMemo(() => {
        const merged = preview.includes('{{body}}') ? preview.replaceAll('{{body}}', sampleBody) : preview + sampleBody;

        // "Powered by newsletter" closes every email that is sent: the preview shows it where it will be.
        const end = merged.toLowerCase().lastIndexOf('</body>');
        const complete = end === -1 ? merged + badge : merged.slice(0, end) + badge + merged.slice(end);

        return Object.entries(sample)
            .reduce((html, [placeholder, value]) => html.replaceAll(`{{${placeholder}}}`, value), complete)
            .replaceAll('{{name}}', viewer.user?.name ?? '')
            .replaceAll('{{email}}', viewer.user?.email ?? '')
            .replaceAll(/\{\{(unsubscribe_url|preferences_url|view_in_browser_url)\}\}/g, '#');
    }, [preview, sampleBody, sample, badge, viewer.user]);

    const insertPicture = (event: FormEvent) => {
        event.preventDefault();
        event.stopPropagation();
        if (picture) {
            // With the editor not loaded yet there is no cursor: the picture goes at the end.
            if (insert.current) {
                insert.current(imageTag(picture.url, picture.alt));
            } else {
                form.setData('html_content', `${form.data.html_content}\n${imageTag(picture.url, picture.alt)}`);
            }
        }
        setPicture(null);
    };

    const issues = useMemo(() => lint(form.data.html_content), [form.data.html_content]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (exists) {
            form.put(`/templates/${template.id}`, { preserveScroll: true });
        } else {
            form.post('/templates');
        }
    };

    return (
        <form onSubmit={submit}>
            <Page
                width="full"
                title={exists ? form.data.name || t('Template') : t('New template')}
                description={t('Placeholders: {{body}}, {{name}}, {{email}}, {{unsubscribe_url}}, {{preferences_url}}, {{view_in_browser_url}}, {{organisation_name}}, {{organisation_address}}')}
                actions={
                    <>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/templates">
                                <ArrowLeft className="size-4" />
                                {t('Templates')}
                            </Link>
                        </Button>
                        {exists && (
                            <Button type="button" variant="outline" onClick={() => setHistory(true)} disabled={form.isDirty} title={form.isDirty ? t('Save first: the history shows what was saved.') : undefined}>
                                <History className="size-4" />
                                {t('History')}
                            </Button>
                        )}
                        <Button type="submit" disabled={form.processing}>
                            {exists ? t('Save') : t('Create')}
                        </Button>
                    </>
                }
            >
                <Field label={t('Name')} htmlFor="template-name" error={form.errors.name} className="max-w-md">
                    <Input id="template-name" required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                </Field>

                <div className="grid gap-4 xl:grid-cols-2">
                    <div className="grid gap-2">
                        <div className="flex h-9 items-center justify-between">
                            <span className="text-sm font-medium">HTML</span>
                            <div className="flex items-center gap-3">
                                <span className="text-xs text-muted-foreground tabular-nums">{(new Blob([form.data.html_content]).size / 1024).toFixed(1)} KB</span>
                                <Button type="button" variant="outline" size="sm" onClick={() => setPicking(true)} title={t('Choose a picture from the media library, or upload one: it is written where the cursor is.')}>
                                    <ImagePlus className="size-4" />
                                    {t('Insert image')}
                                </Button>
                            </div>
                        </div>
                        <div className={cn('h-[62vh] overflow-hidden rounded-md border', form.errors.html_content && 'border-destructive')}>
                            <Suspense fallback={<Skeleton className="h-full w-full rounded-none" />}>
                                <CodeEditor value={form.data.html_content} onChange={(value) => form.setData('html_content', value)} insertRef={insert} />
                            </Suspense>
                        </div>
                        {form.errors.html_content && <p className="text-xs font-medium text-destructive">{form.errors.html_content}</p>}
                    </div>

                    <div className="grid gap-2">
                        <div className="flex h-9 items-center justify-between">
                            <span className="text-sm font-medium">{t('Preview')}</span>
                            <Tabs value={device} onValueChange={setDevice}>
                                <TabsList>
                                    <TabsTrigger value="desktop" aria-label={t('Desktop')}>
                                        <Monitor className="size-4" />
                                    </TabsTrigger>
                                    <TabsTrigger value="mobile" aria-label={t('Phone')}>
                                        <Smartphone className="size-4" />
                                    </TabsTrigger>
                                </TabsList>
                            </Tabs>
                        </div>
                        <div className="flex h-[62vh] justify-center overflow-hidden rounded-md border bg-muted/40">
                            <EmailFrame srcDoc={rendered} className={device === 'mobile' ? 'max-w-[390px] border-x' : undefined} />
                        </div>
                    </div>
                </div>

                {issues.length > 0 && (
                    <ul className="grid gap-1.5 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm">
                        {issues.map((issue) => (
                            <li key={issue} className="flex items-start gap-2">
                                <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" />
                                {t(issue)}
                            </li>
                        ))}
                    </ul>
                )}
                {exists && <VersionHistory basePath={`/templates/${template.id}/versions`} open={history} onOpenChange={setHistory} />}
            </Page>
            <MediaPicker open={picking} onOpenChange={setPicking} onSelect={(url) => setPicture({ url, alt: '' })} />
            <Dialog open={picture !== null} onOpenChange={(open) => !open && setPicture(null)}>
                <DialogContent>
                    {/* A form of its own: sending it must not save the template behind it. */}
                    <form onSubmit={insertPicture} className="grid gap-5">
                        <DialogHeader>
                            <DialogTitle>{t('Insert image')}</DialogTitle>
                            <DialogDescription>{t('It is written where the cursor is, as wide as the column and smaller on a phone.')}</DialogDescription>
                        </DialogHeader>
                        {picture && <img src={picture.url} alt="" className="mx-auto max-h-48 rounded-md border object-contain" />}
                        <Field label={t('Description')} htmlFor="picture-alt" hint={t('Read aloud by screen readers and shown when pictures are blocked. Leave it empty for a decoration.')}>
                            <Input id="picture-alt" autoFocus maxLength={200} value={picture?.alt ?? ''} onChange={(event) => picture && setPicture({ ...picture, alt: event.target.value })} />
                        </Field>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setPicture(null)}>
                                {t('Cancel')}
                            </Button>
                            <Button type="submit">{t('Insert')}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </form>
    );
}
