import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Code, History, ImagePlus, Paintbrush, Sparkles, TriangleAlert } from 'lucide-react';
import { lazy, Suspense, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import type { InsertIntoEditor } from '@/components/code-editor';
import { Confirm } from '@/components/confirm';
import { Field } from '@/components/field';
import { MediaPicker } from '@/components/media-picker';
import { Page } from '@/components/page';
import { DesignPanel, DesignPreview, useRenderedDesign, withSocial, type Design, type DesignOptions } from '@/components/template-design';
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

interface Props {
    template: { id: string | null; name: string; html_content: string; design: Design | null };
    /** The HTML the design draws: different from the template's when it was changed by hand. */
    generated: string | null;
    sampleBody: string;
    sample: Record<string, string>;
    badge: string;
    options: DesignOptions;
}

export default function TemplateEdit({ template, generated: initiallyGenerated, sampleBody: initialSample, sample, badge, options }: Props) {
    const viewer = useViewer();
    const form = useForm<{ name: string; html_content: string; design: Design | null }>({ name: template.name, html_content: template.html_content, design: template.design ? withSocial(template.design) : null });
    const insert = useRef<InsertIntoEditor | null>(null);
    const [picking, setPicking] = useState(false);
    const [picture, setPicture] = useState<{ url: string; alt: string } | null>(null);
    const [history, setHistory] = useState(false);
    const [preview, setPreview] = useState(template.html_content);
    const [pane, setPane] = useState(template.design ? 'design' : 'html');
    const [generated, setGenerated] = useState(initiallyGenerated);
    const [sampleBody, setSampleBody] = useState(initialSample);
    const [replaceHandEdits, setReplaceHandEdits] = useState(false);
    const [pending, setPending] = useState<Design | null>(null);
    const exists = template.id !== null;
    const design = form.data.design;
    const handEdited = design !== null && generated !== null && form.data.html_content !== generated;

    const initial = useMemo(() => (template.design && initiallyGenerated !== null ? { design: withSocial(template.design), html: initiallyGenerated, sample: initialSample, preview: '' } : null), [template.design, initiallyGenerated, initialSample]);
    const { rendered, problem, busy } = useRenderedDesign(design, initial);

    // A new drawing of the design becomes the HTML of the template.
    useEffect(() => {
        if (rendered && rendered.html !== generated) {
            form.setData('html_content', rendered.html);
            setGenerated(rendered.html);
            setSampleBody(rendered.sample);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [rendered]);

    // Changes made by hand are only replaced once that has been agreed to.
    const changeDesign = (next: Design) => {
        if (handEdited && !replaceHandEdits) {
            setPending(next);

            return;
        }
        form.setData('design', next);
    };

    // The preview follows the editor half a second behind, so typing stays smooth.
    useEffect(() => {
        const timer = setTimeout(() => setPreview(form.data.html_content), 400);

        return () => clearTimeout(timer);
    }, [form.data.html_content]);

    const merged = useMemo(() => {
        const withBody = preview.includes('{{body}}') ? preview.replaceAll('{{body}}', sampleBody) : preview + sampleBody;

        // "Powered by newsletter" closes every email that is sent: the preview shows it where it will be.
        const end = withBody.toLowerCase().lastIndexOf('</body>');
        const complete = end === -1 ? withBody + badge : withBody.slice(0, end) + badge + withBody.slice(end);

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
    const errors = form.errors as Record<string, string | undefined>;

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
                        <Button type="submit" disabled={form.processing || busy}>
                            {exists ? t('Save') : t('Create')}
                        </Button>
                    </>
                }
            >
                <Field label={t('Name')} htmlFor="template-name" error={form.errors.name} className="max-w-md">
                    <Input id="template-name" required maxLength={255} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                </Field>

                {design === null && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-dashed px-4 py-3 text-sm">
                        <span className="flex items-center gap-2 text-muted-foreground">
                            <Sparkles className="size-4 shrink-0" />
                            {t('This template is written in HTML. Templates from the gallery also have a Design tab: colours, light or dark, fonts and links, changed without code.')}
                        </span>
                        <Button type="button" variant="outline" size="sm" asChild>
                            <Link href="/templates/starters">{t('Open the gallery')}</Link>
                        </Button>
                    </div>
                )}

                <div className="grid gap-4 xl:grid-cols-2">
                    <div className="grid min-w-0 gap-2">
                        <div className="flex h-9 items-center justify-between gap-2">
                            {design !== null ? (
                                <Tabs value={pane} onValueChange={setPane}>
                                    <TabsList>
                                        <TabsTrigger value="design">
                                            <Paintbrush className="size-4" />
                                            {t('Design')}
                                        </TabsTrigger>
                                        <TabsTrigger value="html">
                                            <Code className="size-4" />
                                            HTML
                                        </TabsTrigger>
                                    </TabsList>
                                </Tabs>
                            ) : (
                                <span className="text-sm font-medium">HTML</span>
                            )}
                            {pane === 'html' || design === null ? (
                                <div className="flex items-center gap-3">
                                    <span className="text-xs text-muted-foreground tabular-nums">{(new Blob([form.data.html_content]).size / 1024).toFixed(1)} KB</span>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setPicking(true)} title={t('Choose a picture from the media library, or upload one: it is written where the cursor is.')}>
                                        <ImagePlus className="size-4" />
                                        {t('Insert image')}
                                    </Button>
                                </div>
                            ) : (
                                problem && <span className="truncate text-xs text-destructive">{problem.message}</span>
                            )}
                        </div>
                        {design !== null && pane === 'design' ? (
                            <div className="h-[66vh] overflow-y-auto rounded-md border p-4">
                                {handEdited && (
                                    <div className="mb-5 flex items-start gap-2 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm">
                                        <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" />
                                        {t('The HTML was changed by hand. Changing the design draws it again and replaces those changes: you will be asked first.')}
                                    </div>
                                )}
                                <DesignPanel design={design} onChange={changeDesign} options={options} showLayout errors={{ ...problem?.errors, ...errors }} />
                            </div>
                        ) : (
                            <div className={cn('h-[66vh] overflow-hidden rounded-md border', form.errors.html_content && 'border-destructive')}>
                                <Suspense fallback={<Skeleton className="h-full w-full rounded-none" />}>
                                    <CodeEditor value={form.data.html_content} onChange={(value) => form.setData('html_content', value)} insertRef={insert} />
                                </Suspense>
                            </div>
                        )}
                        {form.errors.html_content && <p className="text-xs font-medium text-destructive">{form.errors.html_content}</p>}
                    </div>

                    <DesignPreview srcDoc={merged} mode={design?.mode ?? 'light'} busy={busy} className="h-[calc(66vh+2.75rem)]" />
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
            <Confirm
                open={pending !== null}
                onOpenChange={(open) => !open && setPending(null)}
                title={t('Replace the changes made by hand?')}
                description={t('The HTML of this template was changed by hand. Applying the design draws it again from the design, and those changes are lost — unless you bring them back from the history.')}
                confirmLabel={t('Apply the design')}
                onConfirm={() => {
                    setReplaceHandEdits(true);
                    if (pending) {
                        form.setData('design', pending);
                    }
                    setPending(null);
                }}
            />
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
