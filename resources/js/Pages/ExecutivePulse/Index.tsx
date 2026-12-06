import { useEffect, useMemo, useState, type ReactNode } from 'react';

import AppLink from '@/components/shared/AppLink';

import AppLayout from '@/Layouts/AppLayout';
import DownloadButton from '@/components/shared/DownloadButton';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { downloadAnnualAchievementReport } from '@/lib/annualAchievementReport';
import { notify } from '@/lib/notify';
import { route } from '@/lib/route';
import { Loader2Icon } from 'lucide-react';

type Metric = { percent: number; submitted: number; owing: number; period_label: string };
type Snapshot = {
    generated_at: string;
    reports: Metric;
    plans: Metric;
    approvals: { open_finance_requests: number; budget_pending_org: number; viewer_pending_total: number };
    action_tasks: { active: number; overdue: number; needs_update: number };
    highlights: string[];
    deadlines: { plan_text?: string | null; report_text?: string | null };
};

type StaffOption = {
    id: string;
    name: string;
    title?: string | null;
    department?: string | null;
    status: string;
};

type AnnualAchievementReportProps = {
    year: number;
    years: number[];
    staffOptionsUrl: string;
    downloadUrl: string;
};

export default function ExecutivePulseIndex({
    snapshot,
    downloadUrl,
    approvalsUrl,
    canGenerateAnnualAchievementReports = false,
    annualAchievementReport = null,
}: {
    snapshot: Snapshot;
    downloadUrl: string;
    approvalsUrl: string;
    canGenerateAnnualAchievementReports?: boolean;
    annualAchievementReport?: AnnualAchievementReportProps | null;
}) {
    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-lg font-semibold">Executive Pulse</h1>
                    <p className="text-muted-foreground text-sm">Generated {snapshot.generated_at}</p>
                </div>
                <DownloadButton href={downloadUrl} />
            </div>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <MetricCard title="Weekly reports" value={`${snapshot.reports.percent}%`}>
                    {snapshot.reports.submitted} submitted · {snapshot.reports.owing} owing
                    <br />
                    {snapshot.reports.period_label}
                </MetricCard>
                <MetricCard title="Weekly plans" value={`${snapshot.plans.percent}%`}>
                    {snapshot.plans.submitted} submitted · {snapshot.plans.owing} owing
                    <br />
                    {snapshot.plans.period_label}
                </MetricCard>
                <MetricCard title="Open finance approvals" value={String(snapshot.approvals.open_finance_requests)}>
                    Budget pending: {snapshot.approvals.budget_pending_org}
                </MetricCard>
                <MetricCard title="Action tasks (current week)" value={String(snapshot.action_tasks.active)}>
                    {snapshot.action_tasks.overdue} overdue · {snapshot.action_tasks.needs_update} need update
                </MetricCard>
            </div>
            <div className="grid gap-6 lg:grid-cols-[1.4fr_1fr]">
                <Card>
                    <CardHeader>
                        <CardTitle>Highlights &amp; blockers</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ul className="list-disc space-y-2 pl-5">
                            {snapshot.highlights.map((item) => (
                                <li key={item}>{item}</li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>Deadlines</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <Deadline label="Plan deadline" value={snapshot.deadlines.plan_text ?? 'No active deadline info'} />
                        <Deadline label="Report deadline" value={snapshot.deadlines.report_text ?? 'No active deadline info'} />
                        <Deadline
                            label="Your pending finance approvals"
                            value={`${snapshot.approvals.viewer_pending_total} pending for you`}
                        />
                        {snapshot.approvals.viewer_pending_total > 0 && (
                            <Button variant="outline" render={<AppLink href={approvalsUrl} />}>
                                Open Approvals
                            </Button>
                        )}
                    </CardContent>
                </Card>
            </div>

            {canGenerateAnnualAchievementReports && annualAchievementReport && (
                <AnnualAchievementReportsSection config={annualAchievementReport} />
            )}
        </div>
    );
}

function AnnualAchievementReportsSection({ config }: { config: AnnualAchievementReportProps }) {
    const [year, setYear] = useState(config.year);
    const [query, setQuery] = useState('');
    const [staffPool, setStaffPool] = useState<StaffOption[]>([]);
    const [selected, setSelected] = useState<StaffOption | null>(null);
    const [searchOpen, setSearchOpen] = useState(false);
    const [loadingStaff, setLoadingStaff] = useState(false);
    const [generating, setGenerating] = useState(false);

    useEffect(() => {
        setYear(config.year);
    }, [config.year]);

    useEffect(() => {
        const controller = new AbortController();

        const load = async () => {
            setLoadingStaff(true);
            try {
                const url = route('annual-achievement-reports.staff-options', { year });
                const response = await fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) {
                    setStaffPool([]);
                    return;
                }
                const payload = (await response.json()) as { staff?: StaffOption[] };
                setStaffPool(Array.isArray(payload.staff) ? payload.staff : []);
            } catch {
                if (!controller.signal.aborted) {
                    setStaffPool([]);
                }
            } finally {
                if (!controller.signal.aborted) {
                    setLoadingStaff(false);
                }
            }
        };

        void load();

        return () => controller.abort();
    }, [year]);

    const filteredStaff = useMemo(() => {
        const term = query.trim().toLowerCase();
        if (term === '') {
            return staffPool.slice(0, 20);
        }

        return staffPool
            .filter((item) => {
                const haystack = [item.name, item.title ?? '', item.department ?? '', item.status]
                    .join(' ')
                    .toLowerCase();

                return haystack.includes(term);
            })
            .slice(0, 20);
    }, [staffPool, query]);

    return (
        <Card data-feature="feature.management.annual_achievement_reports">
            <CardHeader>
                <CardTitle>Annual Achievement Reports</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
                <p className="text-muted-foreground text-sm">
                    Generate a consolidated PDF of submitted weekly achievements for any staff member, including former
                    employees.
                </p>
                <div className="flex flex-wrap gap-3">
                    <select
                        className="border-input bg-background h-9 min-w-[8rem] rounded-md border px-3 text-sm"
                        value={String(year)}
                        disabled={generating}
                        onChange={(event) => {
                            setYear(Number(event.target.value));
                            setSelected(null);
                            setQuery('');
                        }}
                    >
                        {config.years.map((optionYear) => (
                            <option key={optionYear} value={String(optionYear)}>
                                {optionYear}
                            </option>
                        ))}
                    </select>
                    <div className="relative min-w-[16rem] flex-1">
                        <Input
                            value={selected ? selected.name : query}
                            placeholder="Search staff by name, title, or department…"
                            disabled={generating}
                            onFocus={() => setSearchOpen(true)}
                            onBlur={() => {
                                window.setTimeout(() => setSearchOpen(false), 150);
                            }}
                            onChange={(event) => {
                                setSelected(null);
                                setQuery(event.target.value);
                                setSearchOpen(true);
                            }}
                        />
                        {searchOpen && !selected && (
                            <div className="bg-popover absolute z-10 mt-1 max-h-60 w-full overflow-auto rounded-lg border shadow-md">
                                {loadingStaff && (
                                    <p className="text-muted-foreground px-3 py-2 text-xs">Loading staff…</p>
                                )}
                                {!loadingStaff && filteredStaff.length === 0 && (
                                    <p className="text-muted-foreground px-3 py-2 text-xs">
                                        No staff with submitted weekly reports for {year}.
                                    </p>
                                )}
                                {filteredStaff.map((item) => (
                                    <button
                                        key={item.id}
                                        type="button"
                                        className="hover:bg-muted flex w-full items-center justify-between gap-2 px-3 py-2 text-left"
                                        onMouseDown={(event) => event.preventDefault()}
                                        onClick={() => {
                                            setSelected(item);
                                            setQuery('');
                                            setSearchOpen(false);
                                        }}
                                    >
                                        <span>
                                            <span className="block text-sm font-medium">{item.name}</span>
                                            <span className="text-muted-foreground text-xs">
                                                {[item.title, item.department].filter(Boolean).join(' • ')}
                                            </span>
                                        </span>
                                        <Badge variant={item.status === 'active' ? 'outline' : 'secondary'}>
                                            {item.status}
                                        </Badge>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                    <Button
                        type="button"
                        disabled={!selected || generating}
                        onClick={async () => {
                            if (!selected) {
                                return;
                            }
                            setGenerating(true);
                            try {
                                await downloadAnnualAchievementReport(
                                    route('annual-achievement-reports.staff', {
                                        user_id: selected.id,
                                        year,
                                    }),
                                );
                                notify('success', `Report downloaded for ${selected.name}.`);
                            } catch {
                                notify('error', 'Could not generate the report. Please try again.');
                            } finally {
                                setGenerating(false);
                            }
                        }}
                    >
                        {generating ? <Loader2Icon className="animate-spin" /> : null}
                        {generating ? 'Generating…' : 'Generate & Download PDF'}
                    </Button>
                </div>
                {generating && (
                    <p className="text-muted-foreground text-sm">
                        Please do not close this window until generation is complete.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

function MetricCard({ title, value, children }: { title: string; value: string; children: ReactNode }) {
    return (
        <Card>
            <CardContent className="pt-6">
                <p className="text-muted-foreground text-sm">{title}</p>
                <p className="text-xl font-semibold">{value}</p>
                <p className="text-muted-foreground mt-1 text-sm">{children}</p>
            </CardContent>
        </Card>
    );
}

function Deadline({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-muted-foreground text-sm">{label}</p>
            <p>{value}</p>
        </div>
    );
}

ExecutivePulseIndex.layout = (page: ReactNode) => <AppLayout title="Executive Pulse">{page}</AppLayout>;
