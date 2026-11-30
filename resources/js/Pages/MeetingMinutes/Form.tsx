import { useForm } from '@inertiajs/react';

import AppLink from '@/components/shared/AppLink';
import type { ReactNode } from 'react';

import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { notify } from '@/lib/notify';

type Props = {
    period: { id: string; weekNumber: number; year: number; dateRange: string };
    submitUrl: string;
    backUrl: string;
};

export default function MeetingMinutesForm({ period, submitUrl, backUrl }: Props) {
    const form = useForm<{ file: File | null; _method: string }>({
        file: null,
        _method: 'put',
    });
    const submit = () => {
        // Inertia v3 sends a real PUT for form.put(); PHP does not populate
        // $_FILES on PUT, so the PDF never arrives. Spoof via POST + _method.
        form.post(submitUrl, {
            forceFormData: true,
            onSuccess: () => notify('success', 'Meeting minutes updated.'),
            onError: () => notify('error', 'Could not replace minutes. Choose a PDF and try again.'),
        });
    };

    return (
        <div className="mx-auto flex max-w-2xl flex-col gap-6">
            <div>
                <h1 className="text-lg font-semibold">Replace Meeting Minutes</h1>
                <p className="text-muted-foreground">
                    Week {period.weekNumber} of {period.year} · {period.dateRange}
                </p>
            </div>
            <Card>
                <CardHeader>
                    <CardTitle>Minutes PDF</CardTitle>
                </CardHeader>
                <CardContent>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            submit();
                        }}
                    >
                        <Field>
                            <FieldLabel htmlFor="file">PDF file</FieldLabel>
                            <Input
                                id="file"
                                name="file"
                                type="file"
                                accept="application/pdf,.pdf"
                                required
                                onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)}
                            />
                            <FieldError>{form.errors.file}</FieldError>
                            <p className="text-muted-foreground text-xs">PDF only, maximum 10 MB.</p>
                        </Field>
                        <div className="flex gap-2">
                            <Button type="button" variant="outline" render={<AppLink href={backUrl} />}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing} loading={form.processing}>
                                Replace minutes
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    );
}

MeetingMinutesForm.layout = (page: ReactNode) => <AppLayout title="Meeting Minutes">{page}</AppLayout>;
