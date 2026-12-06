import { router, usePage } from '@inertiajs/react';

import AppLink from '@/components/shared/AppLink';
import { Activity, EyeIcon, Loader2Icon, PencilIcon } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';

import AppLayout from '@/Layouts/AppLayout';
import RowActions from '@/components/shared/RowActions';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import type { DocumentRow } from '@/Pages/Documents/DocumentList';
import { downloadAnnualAchievementReport } from '@/lib/annualAchievementReport';
import { notify } from '@/lib/notify';
import { PageHeader, PageShell, PaginationLinks } from '@/lib/page-kit';
import { route } from '@/lib/route';
import type { SharedProps } from '@/types/inertia';

type Period = { id: string; weekNumber: number; year: number; dateRange: string };

type DeadlineStatuses = {
    report_due?: string;
    report_text?: string;
    report_badge?: string;
};

type WeeklyReportSlot = {
    period?: Period | null;
    graceActive?: boolean;
    graceEndsAt?: string | null;
    showAction?: boolean;
    actionUrl?: string | null;
    actionLabel?: string | null;
};

type Props = {
    documents: { data: DocumentRow[]; links?: Array<{ url: string | null; label: string; active: boolean }>; current_page?: number; per_page?: number };
    periods: Period[];
    years: number[];
    currentPeriod?: Period | null;
    deadlineStatuses?: DeadlineStatuses | null;
    weeklyReportSlot?: WeeklyReportSlot | null;
    weeklyReportAlreadySubmitted?: boolean;
    availableTypes?: Record<string, string>;
    returnedDocumentMap?: Record<string, unknown>;
    filters: { period_id?: string; year?: string };
    indexUrl: string;
    annualAchievementReport?: {
        year: number;
        years: number[];
        downloadUrl: string;
    };
};

function formatDeadline(value?: string): string {
    if (!value) {
        return '';
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return value;
    }
    return date.toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    });
}

export default function WeeklyReports({
    documents,
    periods,
    years,
    currentPeriod,
    deadlineStatuses,
    weeklyReportSlot,
    weeklyReportAlreadySubmitted = false,
    availableTypes = {},
    returnedDocumentMap = {},
    filters,
    indexUrl,
    annualAchievementReport,
}: Props) {
    const update = (key: string, value: string) =>
        router.get(indexUrl, { ...filters, [key]: value || undefined }, { preserveState: true });

    const slotPeriod = weeklyReportSlot?.period ?? currentPeriod;
    const showDeadline = Boolean(deadlineStatuses?.report_due) && !weeklyReportAlreadySubmitted;
    const canCreateType = Object.prototype.hasOwnProperty.call(availableTypes, 'weekly_report');
    const currentPage = documents.current_page ?? 1;
    const perPage = documents.per_page ?? 15;
    const isDemo = usePage<SharedProps>().props.auth.user?.isDemo === true;
    const [annualYear, setAnnualYear] = useState(annualAchievementReport?.year ?? new Date().getFullYear());
    const [annualGenerating, setAnnualGenerating] = useState(false);
    const annualYears =
        annualAchievementReport?.years?.length
            ? annualAchievementReport.years
            : years.length
              ? years
              : [annualYear];

    useEffect(() => {
        if (annualAchievementReport?.year != null) {
            setAnnualYear(annualAchievementReport.year);
        }
    }, [annualAchievementReport?.year]);

    return (
        <PageShell>
            <PageHeader title="Weekly Reports" description="Home › Documents › Weekly Reports" />

            {annualAchievementReport && !isDemo && (
                <Card className="shadow-none" data-feature="feature.documents.annual_achievement_report">
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 space-y-0">
                        <div>
                            <CardTitle className="text-base">Annual Achievement Report</CardTitle>
                            <p className="text-muted-foreground mt-1 text-sm">
                                Download a consolidated PDF of your submitted weekly achievements.
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                className="border-input bg-background h-9 min-w-[8rem] rounded-md border px-3 text-sm"
                                value={String(annualYear)}
                                disabled={annualGenerating}
                                onChange={(event) => setAnnualYear(Number(event.target.value))}
                            >
                                {annualYears.map((year) => (
                                    <option key={year} value={String(year)}>
                                        {year}
                                    </option>
                                ))}
                            </select>
                            <Button
                                type="button"
                                disabled={annualGenerating}
                                onClick={async () => {
                                    setAnnualGenerating(true);
                                    try {
                                        await downloadAnnualAchievementReport(
                                            route('annual-achievement-reports.self', { year: annualYear }),
                                        );
                                        notify('success', 'Annual Achievement Report downloaded.');
                                    } catch {
                                        notify('error', 'Could not generate the report. Please try again.');
                                    } finally {
                                        setAnnualGenerating(false);
                                    }
                                }}
                            >
                                {annualGenerating ? <Loader2Icon className="animate-spin" /> : null}
                                {annualGenerating ? 'Generating…' : 'Generate Annual Report'}
                            </Button>
                        </div>
                    </CardHeader>
                    {annualGenerating && (
                        <CardContent>
                            <p className="text-muted-foreground text-sm">
                                Please do not close this window until generation is complete.
                            </p>
                        </CardContent>
                    )}
                </Card>
            )}

            <Card className="shadow-none">
                <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 space-y-0">
                    <CardTitle className="flex items-center gap-2 text-base">
                        <Activity className="text-sky-600 size-4" />
                        Weekly Reports
                    </CardTitle>
                    <div className="flex flex-wrap gap-2">
                        <select
                            className="border-input bg-background h-9 min-w-[10rem] rounded-md border px-3 text-sm"
                            value={filters.period_id ?? ''}
                            onChange={(event) => update('period_id', event.target.value)}
                        >
                            <option value="">All Weeks</option>
                            {currentPeriod && (
                                <option value={currentPeriod.id}>Current Week (Week {currentPeriod.weekNumber})</option>
                            )}
                            {periods
                                .filter((period) => period.id !== currentPeriod?.id)
                                .map((period) => (
                                    <option key={period.id} value={period.id}>
                                        Week {period.weekNumber} • {period.dateRange}
                                    </option>
                                ))}
                        </select>
                        <select
                            className="border-input bg-background h-9 min-w-[8rem] rounded-md border px-3 text-sm"
                            value={filters.year ?? ''}
                            onChange={(event) => update('year', event.target.value)}
                        >
                            <option value="">All Years</option>
                            {years.map((year) => (
                                <option key={year} value={String(year)}>
                                    {year}
                                </option>
                            ))}
                        </select>
                    </div>
                </CardHeader>
                <CardContent className="space-y-4">
                    {showDeadline && (
                        <div
                            className={`flex flex-col gap-3 rounded-md border px-4 py-3 sm:flex-row sm:items-center sm:justify-between ${
                                weeklyReportSlot?.graceActive
                                    ? 'border-amber-200 bg-amber-50 text-amber-950'
                                    : 'border-sky-200 bg-sky-50 text-sky-950'
                            }`}
                        >
                            <div>
                                <div className="font-medium">
                                    Weekly Report Deadline
                                    {slotPeriod && (
                                        <span className="text-muted-foreground font-normal">
                                            {' '}
                                            (for Week {slotPeriod.weekNumber}
                                            {slotPeriod.year ? ` of ${slotPeriod.year}` : ''})
                                        </span>
                                    )}
                                </div>
                                <div className="mt-1 flex flex-wrap items-center gap-2 text-sm">
                                    <strong>{formatDeadline(deadlineStatuses?.report_due)}</strong>
                                    {deadlineStatuses?.report_text && (
                                        <Badge variant="destructive">{deadlineStatuses.report_text}</Badge>
                                    )}
                                </div>
                                {weeklyReportSlot?.graceActive && weeklyReportSlot.graceEndsAt && (
                                    <p className="mt-2 text-xs">
                                        Grace period: you can still create or submit until {formatDeadline(weeklyReportSlot.graceEndsAt)}.
                                    </p>
                                )}
                            </div>
                            {canCreateType && weeklyReportSlot?.showAction && weeklyReportSlot.actionUrl && (
                                <Button render={<AppLink href={weeklyReportSlot.actionUrl} />}>
                                    {weeklyReportSlot.actionLabel ?? 'Create weekly report'}
                                </Button>
                            )}
                        </div>
                    )}

                    {documents.data.length === 0 ? (
                        <div className="text-muted-foreground flex flex-col items-center py-12 text-center">
                            <Activity className="mb-3 size-10 opacity-40" />
                            <p>No weekly reports found.</p>
                        </div>
                    ) : (
                        <>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-12 text-center">No.</TableHead>
                                        <TableHead>Title</TableHead>
                                        <TableHead>Week Period</TableHead>
                                        <TableHead>Name</TableHead>
                                        <TableHead>Created</TableHead>
                                        <TableHead>Last Updated</TableHead>
                                        <TableHead className="text-center">Status</TableHead>
                                        <TableHead className="w-12 text-right">Actions</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {documents.data.map((document, index) => (
                                        <TableRow key={document.id}>
                                            <TableCell className="text-center">{(currentPage - 1) * perPage + index + 1}</TableCell>
                                            <TableCell className="font-medium">{document.title}</TableCell>
                                            <TableCell className="text-muted-foreground text-sm">
                                                {document.period
                                                    ? `Week ${document.period.weekNumber} • ${document.period.dateRange}`
                                                    : '—'}
                                            </TableCell>
                                            <TableCell>{document.userName ?? '—'}</TableCell>
                                            <TableCell className="text-muted-foreground text-sm">{document.createdAt ?? '—'}</TableCell>
                                            <TableCell className="text-muted-foreground text-sm">
                                                {document.updatedAt ?? '—'}
                                                {document.updatedAgo && (
                                                    <span className="block text-xs">{document.updatedAgo}</span>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-center">
                                                <Badge variant={document.state === 'draft' ? 'outline' : 'success'}>
                                                    {document.state === 'draft' ? 'Draft' : 'Submitted'}
                                                </Badge>
                                                {returnedDocumentMap[document.id] != null && (
                                                    <Badge variant="destructive" className="mt-1">
                                                        Returned
                                                    </Badge>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <RowActions
                                                    items={[
                                                        { label: 'View', href: document.showUrl, icon: <EyeIcon /> },
                                                        {
                                                            label: 'Edit',
                                                            href: document.editUrl,
                                                            icon: <PencilIcon />,
                                                            hidden: !document.canEdit,
                                                        },
                                                    ]}
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                            {documents.links && documents.links.length > 3 && (
                                <PaginationLinks links={documents.links} />
                            )}
                        </>
                    )}
                </CardContent>
            </Card>
        </PageShell>
    );
}

WeeklyReports.layout = (page: ReactNode) => <AppLayout title="Weekly Reports">{page}</AppLayout>;
