import { SchoolQuota } from './QuotaPanel';
import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { DialogTitle, Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useEffect, useState } from 'react';

type Assessment = { id: number; title: string; grade_level: number; starts_at?: string | null; ends_at?: string | null; allowed_schedule_dates?: string[] };
type SpecialDay = { date: string; assessment_ids: number[] };
type Slot = { number: number; label: string };
type School = { name: string; npsn: string };
type ScheduleSummary = { assessment_id: number; assessment_title: string; school_npsn: string; session_count: number; student_count: number };
type Schedule = {
    id: number;
    school_npsn: string;
    scheduled_date: string;
    session_number: number;
    starts_at: string;
    ends_at: string;
    assessment: Assessment;
    creator: { name: string };
    student_count: number;
    session_student_count: number;
    session_student_remaining: number;
    participants: Array<{
        id: number;
        name: string;
        student_identifier: string | null;
        pivot: { status: string; started_at: string };
    }>;
};

function nextWeekday(holidays: Record<string, string>, calendarYears: number[]): string {
    const date = new Date();
    date.setDate(date.getDate() + 1);
    for (let attempt = 0; attempt < 366; attempt += 1) {
        if (![0, 6].includes(date.getDay()) && !holidays[dateKey(date)] && calendarYears.includes(date.getFullYear())) break;
        date.setDate(date.getDate() + 1);
    }

    return date.toLocaleDateString('en-CA');
}

function dateKey(date: Date): string {
    return date.toLocaleDateString('en-CA');
}

function addDays(dateValue: string, days: number): string {
    const date = new Date(`${dateValue}T00:00:00`);
    date.setDate(date.getDate() + days);

    return dateKey(date);
}

function addMonths(dateValue: string, months: number): string {
    const date = new Date(`${dateValue.slice(0, 7)}-01T00:00:00`);
    date.setMonth(date.getMonth() + months);

    return `${dateKey(date).slice(0, 7)}-01`;
}

export default function Index({ specialDays, schoolQuotas, assessments, schedules, scheduleSummaries, sessionUsage, slots, fridayExcludedSessions, holidays, calendarYears, capacity, schoolNpsn, canChooseNpsn, schools, defaultStudentCount }: { specialDays: SpecialDay[]; schoolQuotas: SchoolQuota[]; assessments: Assessment[]; schedules: Schedule[]; scheduleSummaries: ScheduleSummary[]; sessionUsage: Record<string, Record<string, number>>; slots: Slot[]; fridayExcludedSessions: number[]; holidays: Record<string, string>; calendarYears: number[]; capacity: { studentsPerSession: number; sessionDurationMinutes: number; sessionCount: number; breakMinutes: number; breakAfterSession: number; daily: number; weekly: number; greenThreshold: number; yellowThreshold: number }; schoolNpsn: string; canChooseNpsn: boolean; schools: School[]; defaultStudentCount: number }) {
    const pageErrors = usePage().props.errors;
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        assessment_id: 0,
        school_npsn: schoolNpsn,
        scheduled_date: nextWeekday(holidays, calendarYears),
        session_number: slots[0]?.number || 1,
        student_count: canChooseNpsn ? defaultStudentCount : 0,
    });
    const [currentTime, setCurrentTime] = useState(Date.now);
    useEffect(() => {
        const timer = window.setInterval(() => setCurrentTime(Date.now()), 15000);
        return () => window.clearInterval(timer);
    }, []);
    const modalSlot = slots.find((slot) => slot.number === data.session_number);
    const modalStartsAt = modalSlot ? new Date(`${data.scheduled_date}T${modalSlot.label.split('–')[0]}:00+07:00`).getTime() : 0;
    const modalEndsAt = modalSlot ? new Date(`${data.scheduled_date}T${modalSlot.label.split('–')[1]}:00+07:00`).getTime() : 0;
    const modalSessionStarted = modalStartsAt <= currentTime && modalEndsAt > currentTime;
    const modalSessionEnded = modalEndsAt <= currentTime;
    const selectedAssessment = assessments.find((assessment) => assessment.id === data.assessment_id);
    const selectedQuota = schoolQuotas.find(quota => quota.assessment_id === data.assessment_id);
    const sharedSessionRemaining = Math.max(0, capacity.studentsPerSession - (sessionUsage[data.scheduled_date]?.[data.session_number] ?? 0));
    const exceedsSchoolQuota = !canChooseNpsn && !!selectedQuota && (selectedQuota.remaining === 0 || data.student_count > selectedQuota.remaining);
    const exceedsSessionCapacity = sharedSessionRemaining === 0 || data.student_count > sharedSessionRemaining;
    const [bookingModalOpen, setBookingModalOpen] = useState(false);
    const [configurationOpen, setConfigurationOpen] = useState(false);
    const infoAssessments = Array.from(new Map(schedules.map((schedule) => [schedule.assessment.id, schedule.assessment])).values()).sort((a, b) => a.title.localeCompare(b.title, 'id'));
    const [infoAssessmentId, setInfoAssessmentId] = useState(infoAssessments[0]?.id ?? 0);
    const selectedInfoAssessmentId = infoAssessments.find((assessment) => assessment.id === infoAssessmentId)?.id ?? infoAssessments[0]?.id ?? 0;
    const [infoSchoolNpsn, setInfoSchoolNpsn] = useState('');
    const [infoDate, setInfoDate] = useState('');
    const [infoStatus, setInfoStatus] = useState('');
    const schoolSchedules = schedules.filter((schedule) => {
        const started = new Date(schedule.starts_at).getTime() <= currentTime;
        const ended = new Date(schedule.ends_at).getTime() <= currentTime;
        const status = ended ? 'ended' : started ? 'ongoing' : 'upcoming';
        return (schedule.assessment.id === selectedInfoAssessmentId)
            && (!infoSchoolNpsn || schedule.school_npsn === infoSchoolNpsn)
            && (!infoDate || schedule.scheduled_date.slice(0, 10) === infoDate)
            && (!infoStatus || status === infoStatus);
    });
    const bookedSessions = Array.from(schoolSchedules.reduce((groups, schedule) => {
        const key = `${schedule.scheduled_date.slice(0, 10)}-${schedule.session_number}`;
        const group = groups.get(key) ?? [];
        group.push(schedule);
        groups.set(key, group);
        return groups;
    }, new Map<string, Schedule[]>()).entries());
    const infoSummaries = scheduleSummaries.filter((summary) => (summary.assessment_id === selectedInfoAssessmentId) && (!infoSchoolNpsn || summary.school_npsn === infoSchoolNpsn));
    const specialDaysForm = useForm<{ special_days: SpecialDay[] }>({ special_days: specialDays });
    const specialDayErrors = specialDaysForm.errors as Record<string, string>;
    const updateSpecialDay = (index: number, changes: Partial<SpecialDay>) => {
        specialDaysForm.setData('special_days', specialDaysForm.data.special_days.map((day, i) => i === index ? { ...day, ...changes } : day));
    };
    const capacityForm = useForm({ student_capacity: capacity.studentsPerSession });
    const durationForm = useForm({
        session_duration_minutes: capacity.sessionDurationMinutes,
        session_count: capacity.sessionCount,
        break_minutes: capacity.breakMinutes,
        break_after_session: capacity.breakAfterSession,
    });
    const configuredMinutes = durationForm.data.session_count * durationForm.data.session_duration_minutes + durationForm.data.break_minutes;
    const previewSlots = Array.from({ length: Math.max(0, Math.min(20, durationForm.data.session_count)) }, (_, index) => {
        const start = 390 + index * durationForm.data.session_duration_minutes
            + (index >= durationForm.data.break_after_session ? durationForm.data.break_minutes : 0);
        const formatTime = (minutes: number) => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
        return { number: index + 1, label: `${formatTime(start)}–${formatTime(start + durationForm.data.session_duration_minutes)}` };
    });
    const [previewFriday, setPreviewFriday] = useState(false);
    const thresholdForm = useForm({ green_threshold: capacity.greenThreshold, yellow_threshold: capacity.yellowThreshold });
    const [expandedScheduleId, setExpandedScheduleId] = useState<number | null>(null);
    const [expandedSessionNumber, setExpandedSessionNumber] = useState<number | null>(null);
    const [sessionDetail, setSessionDetail] = useState<{ date: string; number: number } | null>(null);
    const [sessionDetailSearch, setSessionDetailSearch] = useState('');
    useEffect(() => setSessionDetailSearch(''), [sessionDetail?.date, sessionDetail?.number]);
    const [removalSchedule, setRemovalSchedule] = useState<Schedule | null>(null);
    const removalForm = useForm({ student_count: 0 });
    const openRemoval = (schedule: Schedule) => {
        removalForm.clearErrors();
        removalForm.setData('student_count', schedule.student_count);
        setRemovalSchedule(schedule);
    };
    const sessionDetailBookings = sessionDetail ? schedules.filter(schedule => schedule.scheduled_date.slice(0, 10) === sessionDetail.date && schedule.session_number === sessionDetail.number) : [];
    const sessionDetailSchools = Array.from(sessionDetailBookings.reduce((groups, schedule) => {
        const bookings = groups.get(schedule.school_npsn) ?? [];
        bookings.push(schedule);
        groups.set(schedule.school_npsn, bookings);
        return groups;
    }, new Map<string, Schedule[]>())).sort(([first], [second]) =>
        (schools.find(school => school.npsn === first)?.name ?? first).localeCompare(schools.find(school => school.npsn === second)?.name ?? second, 'id'));
    const sessionDetailSearchTerms = sessionDetailSearch.trim().toLocaleLowerCase('id-ID').split(/\s+/).filter(Boolean);
    const filteredSessionDetailSchools = sessionDetailSchools.filter(([npsn, bookings]) => {
        const searchable = [schools.find(school => school.npsn === npsn)?.name ?? '', npsn,
            ...bookings.map(schedule => `${schedule.assessment.title} Kelas ${schedule.assessment.grade_level}`),
        ].join(' ').toLocaleLowerCase('id-ID');
        return sessionDetailSearchTerms.every(term => searchable.includes(term));
    });
    const [addScheduleModalOpen, setAddScheduleModalOpen] = useState(false);
    const [scheduleListDate, setScheduleListDate] = useState(canChooseNpsn ? dateKey(new Date()) : nextWeekday(holidays, calendarYears));
    const [calendarMonth, setCalendarMonth] = useState(`${scheduleListDate.slice(0, 7)}-01`);
    const selectedScheduleListUsage = sessionUsage[scheduleListDate] ?? {};
    const selectedDateSchedules = schedules.filter((schedule) => schedule.scheduled_date.slice(0, 10) === scheduleListDate && (!selectedAssessment || schedule.assessment.id === selectedAssessment.id));
    const scheduleDateOptions = Array.from({ length: 5 }, (_, index) => addDays(scheduleListDate, index - 2));
    const calendarMonthDate = new Date(`${calendarMonth}T00:00:00`);
    const calendarGridOffset = (calendarMonthDate.getDay() + 6) % 7;
    const calendarDays = Array.from({ length: 42 }, (_, index) => addDays(calendarMonth, index - calendarGridOffset));

    const unavailableDateReason = (dateValue: string, assessment = selectedAssessment): string | null => {
        if (!assessment && !canChooseNpsn) return 'Pilih paket terlebih dahulu untuk melihat tanggal dan sesi yang tersedia.';
        const specialDay = specialDays.find((day) => day.date === dateValue);
        if (assessment && specialDay && !specialDay.assessment_ids.includes(assessment.id)) return 'Hari khusus untuk paket lain. Pilih tanggal atau paket yang diizinkan.';
        if (assessment?.allowed_schedule_dates?.length && !assessment.allowed_schedule_dates.includes(dateValue)) return 'Tanggal ini tidak diizinkan untuk paket yang dipilih.';
        if ((assessment?.starts_at && new Date(`${dateValue}T23:59:59+07:00`) < new Date(assessment.starts_at)) || (assessment?.ends_at && new Date(`${dateValue}T00:00:00+07:00`) >= new Date(assessment.ends_at))) return 'Tanggal berada di luar periode pengerjaan paket.';
        const date = new Date(`${dateValue}T00:00:00`);
        if (dateValue < dateKey(new Date())) return 'Tanggal sudah berlalu.';
        if ([0, 6].includes(date.getDay())) return 'Jadwal tidak tersedia pada Sabtu dan Minggu.';
        if (!calendarYears.includes(date.getFullYear())) return 'Kalender libur tahun ini belum tersedia. Hubungi admin.';
        return holidays[dateValue] ?? null;
    };
    const slotsForDate = (dateValue: string, assessment = selectedAssessment) => {
        if ((!assessment && !canChooseNpsn) || unavailableDateReason(dateValue, assessment)) return [];
        return slots.filter((slot) => {
            if (new Date(`${dateValue}T00:00:00`).getDay() === 5 && fridayExcludedSessions.includes(slot.number)) return false;
            const [start, end] = slot.label.split('–');
            const startsAt = new Date(`${dateValue}T${start}:00+07:00`).getTime();
            const endsAt = new Date(`${dateValue}T${end}:00+07:00`).getTime();
            return endsAt > currentTime
                && (!assessment?.starts_at || startsAt >= new Date(assessment.starts_at).getTime())
                && (!assessment?.ends_at || endsAt <= new Date(assessment.ends_at).getTime());
        });
    };

    const selectAssessment = (id: number) => {
        const assessment = assessments.find((item) => item.id === id);
        clearErrors();
        setData((current) => ({ ...current, assessment_id: id }));
        setExpandedScheduleId(null);
        setExpandedSessionNumber(null);
        setAddScheduleModalOpen(false);
        let candidate = dateKey(new Date());
        if (assessment?.starts_at) {
            const startsOn = new Date(assessment.starts_at).toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });
            if (startsOn > candidate) candidate = startsOn;
        }
        for (let day = 0; day < 366; day += 1) {
            const next = addDays(candidate, day);
            if (slotsForDate(next, assessment).some((slot) => (sessionUsage[next]?.[String(slot.number)] ?? 0) < capacity.studentsPerSession)) {
                setScheduleListDate(next);
                setCalendarMonth(`${next.slice(0, 7)}-01`);
                return;
            }
        }
        setScheduleListDate(candidate);
        setCalendarMonth(`${candidate.slice(0, 7)}-01`);
    };

    const dateCapacity = (dateValue: string) => {
        const availableSlots = slotsForDate(dateValue);
        const usage = sessionUsage[dateValue] ?? {};
        const used = availableSlots.reduce((total, slot) => total + (usage[String(slot.number)] ?? 0), 0);
        const total = capacity.studentsPerSession * availableSlots.length;
        const percentage = total > 0 ? Math.min(100, (used / total) * 100) : 0;

        return {
            remainingSessions: availableSlots.filter((slot) => (usage[String(slot.number)] ?? 0) < capacity.studentsPerSession).length,
            remainingQuota: Math.max(0, total - used),
            percentage,
            unavailable: availableSlots.length === 0,
            full: total === 0 || used >= total,
        };
    };

    const availabilityClasses = (percentage: number, full: boolean) => {
        if (full) return 'border-slate-300 bg-slate-100 text-slate-400';
        if (percentage > capacity.yellowThreshold) return 'border-rose-300 bg-rose-50 text-rose-700';
        if (percentage > capacity.greenThreshold) return 'border-amber-300 bg-amber-50 text-amber-700';

        return 'border-emerald-300 bg-emerald-50 text-emerald-700';
    };

    const moveToAvailableDate = (direction: -1 | 1) => {
        let candidate = scheduleListDate;

        for (let attempt = 0; attempt < 366; attempt += 1) {
            candidate = addDays(candidate, direction);
            const date = new Date(`${candidate}T00:00:00`);
            if (![0, 6].includes(date.getDay()) && (canChooseNpsn ? !dateCapacity(candidate).unavailable : !dateCapacity(candidate).full)) {
                setScheduleListDate(candidate);
                setExpandedScheduleId(null);
                setExpandedSessionNumber(null);
                return;
            }
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(route('schedules.store'), {
            preserveScroll: true,
            onSuccess: () => {
                setAddScheduleModalOpen(false);
                setInfoAssessmentId(data.assessment_id);
                setBookingModalOpen(false);
            },
        });
    };

    const openAddScheduleModal = (sessionNumber: number) => {
        if (!slotsForDate(scheduleListDate).some((slot) => slot.number === sessionNumber)) return;
        clearErrors();
        setData((current) => ({
            ...current,
            scheduled_date: scheduleListDate,
            session_number: sessionNumber,
            student_count: canChooseNpsn ? current.student_count : 0,
        }));
        setAddScheduleModalOpen(true);
    };

    const scheduleAvailability = (
                <section className="toa-panel rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div><h2 className="font-semibold text-slate-900">{canChooseNpsn ? 'Ketersediaan tanggal dan sesi' : '2. Pilih tanggal dan sesi'}</h2><p className="mt-1 text-sm text-slate-500">Sabtu/Minggu, libur nasional, dan cuti bersama tidak tersedia. Khusus Jumat, sesi 3 ditiadakan untuk salat Jumat.</p></div>
                        <Popover className="relative">
                            <PopoverButton onClick={() => setCalendarMonth(`${scheduleListDate.slice(0, 7)}-01`)} className="inline-flex min-w-44 items-center justify-between gap-4 rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium text-slate-800 shadow-sm hover:bg-slate-50">
                                <span>{new Date(`${scheduleListDate}T00:00:00`).toLocaleDateString('id-ID')}</span>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="h-5 w-5" aria-hidden="true"><path d="M6 2v4M18 2v4M3 9h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z" /></svg>
                            </PopoverButton>
                            <PopoverPanel className="absolute left-0 z-30 mt-2 w-80 max-w-full sm:left-auto sm:right-0 sm:max-w-[calc(100vw-3rem)] rounded-xl border border-slate-200 bg-white p-4 shadow-xl">
                                {({ close }) => <>
                                    <div className="flex items-center justify-between gap-3">
                                        <button type="button" onClick={() => setCalendarMonth(addMonths(calendarMonth, -1))} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100" aria-label="Bulan sebelumnya">‹</button>
                                        <p className="font-bold text-slate-900">{calendarMonthDate.toLocaleDateString('id-ID', { month: 'long', year: 'numeric' })}</p>
                                        <button type="button" onClick={() => setCalendarMonth(addMonths(calendarMonth, 1))} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100" aria-label="Bulan berikutnya">›</button>
                                    </div>
                                    <div className="mt-3 grid grid-cols-7 gap-1 text-center text-[11px] font-semibold text-slate-500">{['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'].map((day) => <span key={day} className="py-1">{day}</span>)}</div>
                                    <div className="grid grid-cols-7 gap-1">{calendarDays.map((dateValue) => {
                                        const date = new Date(`${dateValue}T00:00:00`);
                                        const dateStatus = dateCapacity(dateValue);
                                        const outsideMonth = dateValue.slice(0, 7) !== calendarMonth.slice(0, 7);
                                        const weekend = [0, 6].includes(date.getDay());
                                        const disabled = weekend || dateStatus.unavailable || (!canChooseNpsn && dateStatus.full);
                                        const selected = dateValue === scheduleListDate;

                                        return <button key={dateValue} type="button" disabled={disabled} title={unavailableDateReason(dateValue) ?? (dateStatus.unavailable ? 'Tidak ada sesi yang sesuai dengan periode paket' : dateStatus.full ? 'Semua sesi penuh' : `${Math.round(dateStatus.percentage)}% terisi`)} onClick={() => { setScheduleListDate(dateValue); setExpandedScheduleId(null); setExpandedSessionNumber(null); close(); }} className={`relative aspect-square rounded-lg border text-sm font-semibold transition ${disabled ? 'cursor-not-allowed border-slate-200 bg-slate-100 text-slate-400' : availabilityClasses(dateStatus.percentage, dateStatus.full)} ${outsideMonth ? 'opacity-40' : ''} ${selected ? 'ring-2 ring-indigo-500 ring-offset-1' : ''}`}>{date.getDate()}</button>;
                                    })}</div>
                                </>}
                            </PopoverPanel>
                        </Popover>
                    </div>
                    {unavailableDateReason(scheduleListDate) && <p role="status" className="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{unavailableDateReason(scheduleListDate)}</p>}
                    <div className="mt-4 flex items-stretch gap-2">
                        <button type="button" aria-label="Tanggal tersedia sebelumnya" onClick={() => moveToAvailableDate(-1)} className="rounded-lg border border-slate-200 min-h-11 min-w-9 px-2 text-slate-500 hover:bg-slate-50">‹</button>
                        <div className="flex min-w-0 flex-1 gap-2 overflow-x-auto snap-x snap-mandatory sm:grid sm:grid-cols-5">{scheduleDateOptions.map((dateOption) => {
                            const date = new Date(`${dateOption}T00:00:00`);
                            const selected = dateOption === scheduleListDate;
                            const dateStatus = dateCapacity(dateOption);
                            const weekend = [0, 6].includes(date.getDay());
                            const disabled = weekend || dateStatus.unavailable || (!canChooseNpsn && dateStatus.full);

                            return <button key={dateOption} type="button" disabled={disabled} title={unavailableDateReason(dateOption) ?? (dateStatus.unavailable ? 'Tidak ada sesi yang sesuai dengan periode paket' : dateStatus.full ? 'Semua sesi penuh' : `${Math.round(dateStatus.percentage)}% terisi`)} onClick={() => { setScheduleListDate(dateOption); setExpandedScheduleId(null); setExpandedSessionNumber(null); }} className={`min-w-28 shrink-0 snap-center rounded-lg border px-2 py-2 text-center sm:min-w-0 transition ${disabled ? 'cursor-not-allowed border-slate-200 bg-slate-100 text-slate-400' : availabilityClasses(dateStatus.percentage, dateStatus.full)} ${selected ? 'ring-2 ring-indigo-500 ring-offset-1' : ''}`}>
                                <span className="flex items-baseline justify-center gap-1 truncate">
                                    <span className="text-[10px] font-semibold uppercase sm:text-xs">{date.toLocaleDateString('id-ID', { weekday: 'short' })}</span>
                                    <span className="text-base font-bold">{date.getDate()}</span>
                                    <span className="text-[10px] sm:text-xs">{date.toLocaleDateString('id-ID', { month: 'short' })}</span>
                                </span>
                                <span className="mt-1 block truncate border-t border-current/20 pt-1 text-[9px] font-semibold sm:text-[11px]">
                                    {dateStatus.unavailable ? 'Tidak tersedia' : dateStatus.full ? 'Semua sesi penuh' : weekend ? 'Tidak tersedia' : `${dateStatus.remainingSessions} sesi · ${dateStatus.remainingQuota.toLocaleString('id-ID')} kuota`}
                                </span>
                            </button>;
                        })}</div>
                        <button type="button" aria-label="Tanggal tersedia berikutnya" onClick={() => moveToAvailableDate(1)} className="rounded-lg border border-slate-200 min-h-11 min-w-9 px-2 text-slate-500 hover:bg-slate-50">›</button>
                    </div>
                    <div className="mt-6 space-y-3">
                        {slots.map((slot) => {
                            const bookings = selectedDateSchedules.filter((schedule) => schedule.session_number === slot.number);
                            const used = selectedScheduleListUsage[String(slot.number)] ?? 0;
                            const unavailable = !slotsForDate(scheduleListDate).some((availableSlot) => availableSlot.number === slot.number);
                            const remaining = unavailable ? 0 : Math.max(0, capacity.studentsPerSession - used);
                            const percentage = Math.min(100, Math.round((used / capacity.studentsPerSession) * 100));
                            const [startTime, endTime] = slot.label.split('–');
                            const ongoing = !unavailable && new Date(`${scheduleListDate}T${startTime}:00+07:00`).getTime() <= currentTime;
                            const remainingMinutes = Math.max(0, Math.ceil((new Date(`${scheduleListDate}T${endTime}:00+07:00`).getTime() - currentTime) / 60000));

                            return <article key={slot.number} className="overflow-hidden rounded-xl border border-slate-200 bg-white transition hover:border-orange-200 hover:shadow-sm">
                                <div className="grid items-center gap-4 p-4 sm:grid-cols-[100px_minmax(0,1fr)_auto] sm:px-5">
                                    <div><p className="text-xs font-bold uppercase tracking-wide text-orange-600">Sesi {slot.number}</p><p className="mt-1 text-xs text-slate-500">{ongoing ? `Berlangsung · sisa ${remainingMinutes} menit` : `${capacity.sessionDurationMinutes} menit`}</p></div>
                                    <div className="flex items-center gap-3"><div><p className="text-xl font-bold text-slate-900">{startTime}</p><p className="text-xs text-slate-500">Mulai</p></div><div className="min-w-12 flex-1"><div className="flex items-center"><span className="h-2 w-2 rounded-full border-2 border-orange-500 bg-white" /><span className="h-px flex-1 bg-slate-300" /><span className="text-sm text-orange-500">›</span></div></div><div className="text-right"><p className="text-xl font-bold text-slate-900">{endTime}</p><p className="text-xs text-slate-500">Selesai</p></div></div>
                                    <div className="flex flex-wrap items-center justify-between gap-2 sm:justify-end sm:text-right"><span className={`inline-flex rounded-full px-3 py-1 text-xs font-semibold ${remaining > 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{unavailable ? (canChooseNpsn && !selectedAssessment ? 'Tidak tersedia' : 'Tidak tersedia untuk paket ini') : remaining > 0 ? `Sisa ${remaining.toLocaleString('id-ID')} dari ${capacity.studentsPerSession.toLocaleString('id-ID')}` : 'Kuota penuh'}</span>{canChooseNpsn && <button type="button" onClick={() => setSessionDetail({ date: scheduleListDate, number: slot.number })} aria-haspopup="dialog" aria-label={`Detail sekolah sesi ${slot.number}`} className="shrink-0 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 transition hover:bg-indigo-100">Detail</button>}{!canChooseNpsn && bookings.length > 0 && <button type="button" onClick={() => { setExpandedSessionNumber(expandedSessionNumber === slot.number ? null : slot.number); setExpandedScheduleId(null); }} className="shrink-0 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 transition hover:bg-indigo-100">{expandedSessionNumber === slot.number ? 'Sembunyikan' : `Lihat booking (${bookings.length})`}</button>}{!canChooseNpsn && remaining > 0 && assessments.length > 0 && <button type="button" onClick={() => openAddScheduleModal(slot.number)} className="shrink-0 rounded-lg bg-orange-500 px-3 py-2 text-xs font-semibold text-white transition hover:bg-orange-600">+ Tambah</button>}</div>
                                </div>
                                {capacity.breakMinutes > 0 && slot.number === capacity.breakAfterSession && slot.number < slots.length && <p className="border-t border-amber-100 bg-amber-50 px-5 py-2 text-xs font-semibold text-amber-800">Istirahat {capacity.breakMinutes} menit setelah sesi {slot.number}</p>}
                                {unavailable && bookings.length > 0 && <p className="border-t border-amber-100 bg-amber-50 px-5 py-2 text-xs text-amber-800">Pemesanan lama pada tanggal atau sesi ini perlu dipindahkan ke jadwal lain.</p>}
                                <div className="h-1 bg-slate-100"><div className={remaining > 0 ? 'h-full bg-orange-400' : 'h-full bg-rose-500'} style={{ width: `${percentage}%` }} /></div>
                                {!canChooseNpsn && expandedSessionNumber === slot.number && bookings.length > 0 && <div className="border-t border-slate-100 bg-slate-50/60">
                                    <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-2.5 text-xs text-slate-600"><span><strong className="text-slate-900">{bookings.length} booking sekolah</strong></span><span>Total {bookings.reduce((total, schedule) => total + schedule.student_count, 0).toLocaleString('id-ID')} siswa</span></div>
                                    <div className="max-h-[28rem] overflow-auto">
                                        <div className="sticky top-0 z-10 hidden grid-cols-[minmax(240px,2fr)_80px_90px_minmax(130px,1fr)_auto] gap-3 border-b border-slate-200 bg-slate-100 px-4 py-2 text-[10px] font-bold uppercase tracking-wide text-slate-500 lg:grid"><span>Sekolah & paket</span><span>Kuota</span><span>Masuk</span><span>Dibuat oleh</span><span>Aksi</span></div>
                                        <div className="divide-y divide-slate-200">{bookings.map((schedule) => <div key={schedule.id} className="bg-white">
                                            <div className="grid gap-2 px-4 py-3 text-sm lg:grid-cols-[minmax(240px,2fr)_80px_90px_minmax(130px,1fr)_auto] lg:items-center lg:gap-3">
                                                <div className="min-w-0"><p className="truncate font-semibold text-slate-900">{schedule.assessment.title}</p><p className="mt-0.5 truncate text-xs text-slate-500">NPSN <span className="font-mono text-indigo-700">{schedule.school_npsn}</span> · Kelas {schedule.assessment.grade_level}</p></div>
                                                <p className="text-slate-700"><span className="mr-1 text-xs text-slate-400 lg:hidden">Kuota:</span><strong>{schedule.student_count}</strong></p>
                                                <p className="text-slate-700"><span className="mr-1 text-xs text-slate-400 lg:hidden">Masuk:</span><strong>{schedule.participants.length}</strong>/{schedule.student_count}</p>
                                                <p className="truncate text-xs text-slate-600"><span className="mr-1 text-slate-400 lg:hidden">Oleh:</span>{schedule.creator.name}</p>
                                                <div className="flex items-center gap-3 lg:justify-end"><button type="button" onClick={() => setExpandedScheduleId(expandedScheduleId === schedule.id ? null : schedule.id)} className="whitespace-nowrap text-xs font-semibold text-indigo-700 hover:text-indigo-500">{expandedScheduleId === schedule.id ? 'Tutup peserta' : 'Peserta'}</button>{!canChooseNpsn && <button type="button" onClick={() => window.confirm('Hapus jadwal ini?') && router.delete(route('schedules.destroy', schedule.id), { preserveScroll: true })} className="text-xs font-semibold text-rose-700">Hapus</button>}</div>
                                            </div>
                                            {expandedScheduleId === schedule.id && <div className="border-t border-indigo-100 bg-indigo-50/70 px-4 py-3">{schedule.participants.length === 0 ? <p className="text-xs text-slate-500">Belum ada siswa yang mulai mengerjakan.</p> : <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">{schedule.participants.map((participant, index) => <div key={participant.id} className="rounded-md bg-white px-3 py-2 shadow-sm"><p className="truncate text-xs font-semibold text-slate-900">{index + 1}. {participant.name}</p><p className="mt-0.5 truncate text-[11px] text-slate-500">{participant.student_identifier || '-'} · {new Date(participant.pivot.started_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })}</p></div>)}</div>}</div>}
                                        </div>)}</div>
                                    </div>
                                </div>}
                            </article>;
                        })}
                    </div>
                </section>
    );

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Pelaksanaan</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Sesi Sekolah</h1></div>}>
            <Head title="Sesi Sekolah" />
            <InputError message={pageErrors.schedule} className="mx-auto mt-4 max-w-7xl px-4" />
            <div className="mx-auto max-w-7xl space-y-4 px-4 pb-28 pt-4 sm:space-y-6 sm:pt-8 sm:px-6 lg:px-8">
                    {canChooseNpsn && <>
                        <section className="toa-panel rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                            <h2 className="font-semibold text-slate-900">Pantauan ketersediaan sesi</h2>
                            <p className="mt-1 text-sm text-slate-500">Lihat tanggal, jam sesi, sisa kuota, dan detail booking tanpa mengambil sesi. Kapasitas dihitung bersama seluruh paket.</p>
                            <label className="mt-4 block text-sm font-medium text-slate-700">Paket ujian
                                <select value={data.assessment_id} onChange={(event) => selectAssessment(Number(event.target.value))} className="mt-1 block w-full rounded-lg border-slate-300">
                                    <option value={0}>Semua paket</option>
                                    {assessments.map((assessment) => <option key={assessment.id} value={assessment.id}>{assessment.title} · Kelas {assessment.grade_level}</option>)}
                                </select>
                            </label>
                        </section>
                        {scheduleAvailability}
                    </>}
                    <div className="flex justify-end"><Link href={route('schedules.quota.index')} className="rounded-lg border border-indigo-200 bg-white px-4 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">{canChooseNpsn ? 'Kelola pengajuan kuota' : 'Pengajuan tambahan kuota'}</Link></div>
                    <section className="toa-panel rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="font-semibold text-slate-900">{canChooseNpsn ? 'Pantauan sesi yang sudah diambil' : 'Sesi yang diambil sekolah'}</h2>
                            {canChooseNpsn && <button type="button" onClick={() => router.reload({ only: ['schedules', 'scheduleSummaries', 'sessionUsage', 'schoolQuotas'] })} className="rounded-lg border border-indigo-200 px-3 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">Perbarui data</button>}
                        </div>
                        <p className="mt-1 text-sm text-slate-500">Pilih paket soal untuk melihat tanggal, jam sesi, kuota sekolah, dan peserta yang sudah masuk pada paket tersebut.</p>
                        <div className={`toa-filter-grid toa-filter-inline mt-3 grid gap-4 sm:mt-4 ${canChooseNpsn ? 'sm:grid-cols-2 lg:grid-cols-4' : ''}`}>
                            <label className={`text-sm font-medium text-slate-700 ${canChooseNpsn ? '' : 'col-span-2'}`}>Paket ujian
                                <select value={selectedInfoAssessmentId} disabled={infoAssessments.length === 0} onChange={(event) => { setInfoAssessmentId(Number(event.target.value)); setExpandedScheduleId(null); }} className="mt-1 block w-full rounded-lg border-slate-300">
                                    {infoAssessments.length === 0 && <option value={0}>Belum ada paket yang diambil</option>}
                                    {infoAssessments.map((assessment) => <option key={assessment.id} value={assessment.id}>{assessment.title}</option>)}
                                </select>
                            </label>
                            {canChooseNpsn && <label className="text-sm font-medium text-slate-700">Sekolah
                                <select value={infoSchoolNpsn} onChange={(event) => { setInfoSchoolNpsn(event.target.value); setExpandedScheduleId(null); }} className="mt-1 block w-full rounded-lg border-slate-300">
                                    <option value="">Semua sekolah</option>
                                    {schools.map((school) => <option key={school.npsn} value={school.npsn}>{school.name} · {school.npsn}</option>)}
                                </select>
                            </label>}
                            {canChooseNpsn && <>
                                <label className="text-sm font-medium text-slate-700">Tanggal sesi
                                    <input type="date" value={infoDate} onChange={(event) => { setInfoDate(event.target.value); setExpandedScheduleId(null); }} className="mt-1 block w-full rounded-lg border-slate-300" />
                                </label>
                                <label className="text-sm font-medium text-slate-700">Status pelaksanaan
                                    <select value={infoStatus} onChange={(event) => { setInfoStatus(event.target.value); setExpandedScheduleId(null); }} className="mt-1 block w-full rounded-lg border-slate-300">
                                        <option value="">Semua status</option><option value="upcoming">Mendatang</option><option value="ongoing">Berlangsung</option><option value="ended">Selesai</option>
                                    </select>
                                </label>
                            </>}
                        </div>
                        {canChooseNpsn && <button type="button" onClick={() => { setInfoSchoolNpsn(''); setInfoDate(''); setInfoStatus(''); setExpandedScheduleId(null); }} className="mt-3 text-sm font-semibold text-indigo-700 hover:text-indigo-500">Reset filter</button>}
                        <div className="toa-summary-grid mt-3 grid gap-3 sm:mt-5 sm:grid-cols-3">
                            <div className="rounded-xl bg-indigo-50 p-4"><p className="text-xs text-indigo-700">{canChooseNpsn ? 'Sesi terambil · tanggal & nomor sesi' : 'Sesi diambil'}</p><p className="mt-1 text-2xl font-bold text-indigo-900">{canChooseNpsn ? bookedSessions.length : schoolSchedules.length}</p>{canChooseNpsn && <p className="mt-1 text-xs text-indigo-700">{schoolSchedules.length} booking sekolah sesuai filter</p>}</div>
                            <div className="rounded-xl bg-emerald-50 p-4"><p className="text-xs text-emerald-700">Total kuota sekolah</p><p className="mt-1 text-2xl font-bold text-emerald-900">{schoolSchedules.reduce((total, schedule) => total + schedule.student_count, 0).toLocaleString('id-ID')}</p></div>
                            <div className="rounded-xl bg-slate-50 p-4"><p className="text-xs text-slate-600">Peserta sudah masuk</p><p className="mt-1 text-2xl font-bold text-slate-900">{schoolSchedules.reduce((total, schedule) => total + schedule.participants.length, 0).toLocaleString('id-ID')}</p></div>
                        </div>
                    </section>
                    {!canChooseNpsn && infoSummaries.length > 0 && <section className="grid gap-3 lg:grid-cols-2 xl:grid-cols-3" aria-label="Ringkasan paket yang diambil">{infoSummaries.map((summary) => <div key={`${summary.assessment_id}-${summary.school_npsn}`} className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p className="font-semibold text-slate-900">{summary.assessment_title}</p>{canChooseNpsn && <p className="mt-1 text-xs text-slate-500">{schools.find((school) => school.npsn === summary.school_npsn)?.name || `NPSN ${summary.school_npsn}`}</p>}<p className="mt-2 text-sm text-slate-600">{summary.session_count} sesi · {summary.student_count.toLocaleString('id-ID')} kuota siswa</p></div>)}</section>}
                    {canChooseNpsn && schoolSchedules.length > 0 && <h2 className="font-semibold text-slate-900">Detail booking dan peserta</h2>}
                    {schoolSchedules.length === 0 ? <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center"><p className="text-sm text-slate-600">{schedules.length === 0 ? 'Sekolah belum mengambil sesi try out.' : 'Belum ada sesi yang sesuai dengan filter ini.'}</p>{!canChooseNpsn && <button type="button" onClick={() => setBookingModalOpen(true)} className="mt-4 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Ambil Jadwal</button>}</div> : (
                        <section className="space-y-3" aria-label="Daftar sesi yang diambil">
                            {schoolSchedules.map((schedule) => {
                                const started = new Date(schedule.starts_at).getTime() <= currentTime;
                                const ended = new Date(schedule.ends_at).getTime() <= currentTime;
                                const status = ended ? 'Selesai' : started ? 'Berlangsung' : 'Mendatang';
                                const formatTime = (value: string) => new Date(value).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta' });
                                return <article key={schedule.id} className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                                    <div className="flex flex-col gap-2 p-3 sm:flex-row sm:gap-4 sm:p-5 sm:items-start sm:justify-between">
                                        <div><div className="flex flex-wrap items-center gap-2"><h3 className="font-semibold text-slate-900">{schedule.assessment.title}</h3><span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${ended ? 'bg-slate-100 text-slate-600' : started ? 'bg-emerald-100 text-emerald-800' : 'bg-indigo-100 text-indigo-800'}`}>{status}</span></div>
                                            {canChooseNpsn && <p className="mt-1 text-sm text-slate-600">{schools.find((school) => school.npsn === schedule.school_npsn)?.name || `NPSN ${schedule.school_npsn}`} · {schedule.school_npsn}</p>}
                                            <p className="mt-2 text-sm text-slate-700">{new Date(schedule.starts_at).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Asia/Jakarta' })}</p>
                                            <p className="mt-1 text-sm font-semibold text-indigo-700">Sesi {schedule.session_number} · {formatTime(schedule.starts_at)}–{formatTime(schedule.ends_at)} WIB</p>
                                            <p className="mt-2 text-xs text-slate-500">Diambil oleh {schedule.creator.name} · Kelas {schedule.assessment.grade_level}</p>
                                        </div>
                                        <div className="sm:text-right"><p className="text-sm text-slate-600">Kuota sekolah <strong className="text-slate-900">{schedule.student_count} siswa</strong></p><p className="mt-1 text-sm text-slate-600">Sudah masuk <strong className="text-emerald-700">{schedule.participants.length}</strong> · sisa {Math.max(0, schedule.student_count - schedule.participants.length)}</p><button type="button" onClick={() => setExpandedScheduleId(expandedScheduleId === schedule.id ? null : schedule.id)} aria-expanded={expandedScheduleId === schedule.id} className="mt-2 min-h-11 rounded-lg border border-indigo-200 sm:mt-3 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-100">{expandedScheduleId === schedule.id ? 'Tutup peserta' : 'Lihat peserta'}</button></div>
                                    </div>
                                    {expandedScheduleId === schedule.id && <div className="toa-panel border-t border-slate-200 bg-slate-50 p-5">{schedule.participants.length === 0 ? <p className="text-sm text-slate-500">Belum ada siswa yang mulai mengerjakan.</p> : <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">{schedule.participants.map((participant) => <div key={participant.id} className="rounded-lg border border-slate-200 bg-white p-3"><p className="text-sm font-semibold text-slate-900">{participant.name}</p><p className="mt-1 text-xs text-slate-500">NISN {participant.student_identifier || '—'}</p><p className="mt-1 text-xs text-slate-500">Masuk {formatTime(participant.pivot.started_at)} WIB</p></div>)}</div>}</div>}
                                </article>;
                            })}
                        </section>
                    )}
            </div>

            {canChooseNpsn ? <button type="button" onClick={() => setConfigurationOpen(true)} className="fixed bottom-6 right-4 z-40 min-h-14 rounded-full bg-indigo-600 px-6 py-3.5 text-sm font-bold text-white shadow-lg hover:bg-indigo-500 sm:right-6" aria-haspopup="dialog">Konfigurasi Sesi</button> : <button type="button" onClick={() => { setAddScheduleModalOpen(false); setBookingModalOpen(true); }} className="fixed bottom-6 right-4 z-40 inline-flex min-h-14 items-center gap-2 rounded-full bg-orange-500 px-6 py-3.5 text-sm font-bold text-white shadow-lg transition hover:bg-orange-600 focus:outline-none focus:ring-4 focus:ring-orange-200 sm:right-6" aria-haspopup="dialog">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="h-5 w-5"><path d="M12 5v14M5 12h14" /></svg>
                Ambil Jadwal
            </button>}

            {canChooseNpsn && <Modal show={sessionDetail !== null} maxWidth="4xl" onClose={() => setSessionDetail(null)}>
                <div className="flex max-h-[calc(100dvh-3rem)] flex-col sm:max-h-[85dvh]">
                    <div className="flex shrink-0 items-start justify-between gap-3 border-b border-slate-200 px-4 py-3">
                        <div>
                            <DialogTitle className="text-base font-bold text-slate-900">Detail sekolah · Sesi {sessionDetail?.number}</DialogTitle>
                            {sessionDetail && <p className="mt-0.5 text-xs text-slate-500">{new Date(`${sessionDetail.date}T00:00:00`).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })} · {slots.find(slot => slot.number === sessionDetail.number)?.label} WIB</p>}
                        </div>
                        <button type="button" onClick={() => setSessionDetail(null)} aria-label="Tutup detail sesi" className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-xl text-slate-500 hover:bg-slate-100">×</button>
                    </div>
                    <div className="shrink-0 space-y-3 px-4 py-3">
                        <div className="grid grid-cols-3 gap-2 rounded-lg bg-indigo-50 px-3 py-2 text-indigo-900">
                            <div><p className="text-xs">Sekolah</p><p className="text-lg font-bold">{sessionDetailSchools.length}</p></div>
                            <div><p className="text-xs">Kuota diambil</p><p className="text-lg font-bold">{sessionDetailBookings.reduce((total, schedule) => total + schedule.student_count, 0).toLocaleString('id-ID')}</p></div>
                            <div><p className="text-xs">Sudah masuk</p><p className="text-lg font-bold">{sessionDetailBookings.reduce((total, schedule) => total + schedule.participants.length, 0).toLocaleString('id-ID')}</p></div>
                        </div>
                        <div>
                            <label htmlFor="session-school-search" className="sr-only">Cari nama sekolah, NPSN, atau paket</label>
                            <div className="relative">
                                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"><circle cx="10.5" cy="10.5" r="6.5" /><path d="m16 16 4 4" /></svg>
                                <input id="session-school-search" type="search" value={sessionDetailSearch} onChange={event => setSessionDetailSearch(event.target.value)} placeholder="Cari nama sekolah, NPSN, atau paket…" className="block w-full rounded-lg border-slate-300 py-2 pl-9 text-sm focus:border-indigo-500 focus:ring-indigo-500" />
                            </div>
                            <p role="status" className="mt-1.5 text-xs text-slate-500">{filteredSessionDetailSchools.length} dari {sessionDetailSchools.length} sekolah · Seluruh paket pada sesi ini</p>
                        </div>
                    </div>
                    <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pb-3">
                        {sessionDetailSchools.length === 0 ? <p className="rounded-lg border border-dashed border-slate-300 p-4 text-center text-sm text-slate-500">Belum ada sekolah yang mengambil sesi ini.</p> : filteredSessionDetailSchools.length === 0 ? <div className="rounded-lg border border-dashed border-slate-300 p-4 text-center text-sm text-slate-500"><p>Tidak ada sekolah yang cocok dengan pencarian.</p><button type="button" onClick={() => setSessionDetailSearch('')} className="mt-2 font-semibold text-indigo-700 hover:underline">Hapus pencarian</button></div> : <div className="space-y-2">
                            {filteredSessionDetailSchools.map(([npsn, bookings]) => <article key={npsn} className="rounded-lg border border-slate-200 px-3 py-2">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0"><h3 className="break-words text-sm font-semibold text-slate-900">{schools.find(school => school.npsn === npsn)?.name ?? `NPSN ${npsn}`}</h3><p className="text-xs text-slate-500">NPSN {npsn}</p></div>
                                    <p className="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">{bookings.reduce((total, schedule) => total + schedule.student_count, 0).toLocaleString('id-ID')} peserta</p>
                                </div>
                                <div className="mt-1.5 divide-y divide-slate-100 border-t border-slate-100">{bookings.map(schedule => <div key={schedule.id} className="flex items-center justify-between gap-2 py-1.5">
                                    <div className="min-w-0 flex-1 text-xs sm:flex sm:flex-wrap sm:items-center sm:justify-between sm:gap-x-3">
                                        <span className="block break-words text-slate-700">{schedule.assessment.title} · Kelas {schedule.assessment.grade_level}</span>
                                        <span className="block text-slate-500">{schedule.student_count.toLocaleString('id-ID')} kuota · {schedule.participants.length.toLocaleString('id-ID')} sudah masuk</span>
                                    </div>
                                    <button type="button" onClick={() => openRemoval(schedule)} aria-label={`Hapus kuota ${schedule.assessment.title} sekolah ${schools.find(school => school.npsn === npsn)?.name ?? npsn}`} className="shrink-0 rounded-md border border-rose-200 px-2 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50">Hapus</button>
                                </div>)}</div>
                            </article>)}
                        </div>}
                    </div>
                    <div className="flex shrink-0 justify-end border-t border-slate-200 px-4 py-2"><button type="button" onClick={() => setSessionDetail(null)} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Tutup</button></div>
                </div>
            </Modal>}

            {canChooseNpsn && <Modal show={removalSchedule !== null} maxWidth="md" closeable={!removalForm.processing} onClose={() => setRemovalSchedule(null)}>
                <form onSubmit={(event) => {
                    event.preventDefault();
                    if (!removalSchedule) return;
                    removalForm.delete(route('schedules.destroy', removalSchedule.id), {
                        preserveScroll: true,
                        onSuccess: () => setRemovalSchedule(null),
                    });
                }} className="p-6">
                    <DialogTitle className="text-lg font-bold text-slate-900">Hapus kuota sesi sekolah</DialogTitle>
                    {removalSchedule && <>
                        <p className="mt-3 text-sm font-semibold text-slate-800">{schools.find((school) => school.npsn === removalSchedule.school_npsn)?.name ?? `NPSN ${removalSchedule.school_npsn}`}</p>
                        <p className="mt-1 text-sm text-slate-600">{removalSchedule.assessment.title} · Sesi {removalSchedule.session_number} · {new Date(removalSchedule.starts_at).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' })}</p>
                        <label className="mt-4 block text-sm font-medium text-slate-700">Jumlah kuota yang dihapus
                            <input type="number" required min={1} max={removalSchedule.student_count} value={removalForm.data.student_count} onChange={(event) => removalForm.setData('student_count', Number(event.target.value))} className="mt-2 block w-full rounded-lg border-slate-300" />
                        </label>
                        <p className="mt-2 text-sm text-slate-600">Dari {removalSchedule.student_count} kuota, tersisa {Math.max(0, removalSchedule.student_count - removalForm.data.student_count)} setelah dihapus.</p>
                        <p className="mt-2 text-xs text-slate-500">Hapus semua kuota untuk membatalkan booking ini. Kurangi angkanya untuk menghapus sebagian. Hasil ujian yang sudah ada tetap disimpan.</p>
                        {removalSchedule.participants.length > 0 && <p className="mt-2 text-xs text-amber-700">{removalSchedule.participants.length} peserta sudah masuk. Jika menghapus sebagian, sisa kuota harus mencukupi peserta tersebut.</p>}
                    </>}
                    <InputError message={removalForm.errors.student_count || (removalForm.errors as Record<string, string>).schedule} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" disabled={removalForm.processing} onClick={() => setRemovalSchedule(null)} className="rounded-lg border px-4 py-2 text-sm font-semibold">Batal</button>
                        <button disabled={removalForm.processing || !removalSchedule || !Number.isInteger(removalForm.data.student_count) || removalForm.data.student_count < 1 || removalForm.data.student_count > removalSchedule.student_count} className="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{removalForm.processing ? 'Menghapus...' : removalForm.data.student_count === removalSchedule?.student_count ? 'Hapus semua kuota' : 'Hapus sebagian kuota'}</button>
                    </div>
                </form>
            </Modal>}

            {canChooseNpsn && <Modal show={configurationOpen} maxWidth="7xl" onClose={() => { if (!capacityForm.processing && !durationForm.processing && !thresholdForm.processing) setConfigurationOpen(false); }}>
                <div className="toa-panel flex items-center justify-between border-b border-slate-200 p-5"><DialogTitle className="text-lg font-bold text-slate-900">Konfigurasi Sesi</DialogTitle><button type="button" aria-label="Tutup konfigurasi sesi" onClick={() => setConfigurationOpen(false)} className="rounded-lg border px-3 py-2 text-sm">Tutup</button></div>
<section className="toa-panel rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"><h2 className="font-semibold text-slate-900">Konfigurasi sesi</h2><p className="mt-1 text-sm text-slate-500">Atur kapasitas, jumlah sesi, durasi, istirahat, dan indikator warna ketersediaan tanggal.</p><div className="mt-5 grid gap-6 lg:grid-cols-2 xl:grid-cols-3"><form onSubmit={(event) => { event.preventDefault(); capacityForm.patch(route('schedules.capacity.update'), { preserveScroll: true }); }} className="rounded-xl border border-slate-200 p-4"><label className="block text-sm font-medium text-slate-700">Maksimal siswa per sesi<input type="number" min={1} max={100000} value={capacityForm.data.student_capacity} onChange={(event) => capacityForm.setData('student_capacity', Number(event.target.value))} className="mt-2 block w-full rounded-lg border-slate-300" /><InputError message={capacityForm.errors.student_capacity} className="mt-1" /></label><p className="mt-2 text-xs text-slate-500">Penurunan kapasitas mengurangi kuota booking dari pendaftar terakhir pada setiap sesi yang belum berakhir. Booking dengan kuota 0 dibatalkan. Kuota peserta yang sudah mulai ujian tetap dilindungi.</p><button disabled={capacityForm.processing} className="mt-3 rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{capacityForm.processing ? 'Menyimpan...' : 'Simpan kapasitas'}</button></form><form onSubmit={(event) => { event.preventDefault(); durationForm.patch(route('schedules.duration.update'), { preserveScroll: true }); }} className="rounded-xl border border-slate-200 p-4"><h3 className="font-semibold text-slate-800">Sesi dan istirahat</h3>
                            <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                <label className="text-sm font-medium text-slate-700">Jumlah sesi per hari<input type="number" min={1} max={20} value={durationForm.data.session_count} onChange={(event) => durationForm.setData('session_count', Number(event.target.value))} className="mt-2 block w-full rounded-lg border-slate-300" /><InputError message={durationForm.errors.session_count} className="mt-1" /></label>
                                <label className="text-sm font-medium text-slate-700">Durasi satu sesi (menit)<input type="number" min={30} max={600} value={durationForm.data.session_duration_minutes} onChange={(event) => durationForm.setData('session_duration_minutes', Number(event.target.value))} className="mt-2 block w-full rounded-lg border-slate-300" /><InputError message={durationForm.errors.session_duration_minutes} className="mt-1" /></label>
                                <label className="text-sm font-medium text-slate-700">Istirahat (menit)<input type="number" min={0} max={570} value={durationForm.data.break_minutes} onChange={(event) => durationForm.setData('break_minutes', Number(event.target.value))} className="mt-2 block w-full rounded-lg border-slate-300" /><span className="mt-1 block text-xs text-slate-500">Isi 0 untuk tanpa istirahat.</span><InputError message={durationForm.errors.break_minutes} className="mt-1" /></label>
                                <label className="text-sm font-medium text-slate-700">Istirahat setelah sesi<input type="number" min={1} max={Math.max(1, durationForm.data.session_count - 1)} disabled={durationForm.data.break_minutes === 0} value={durationForm.data.break_after_session} onChange={(event) => durationForm.setData('break_after_session', Number(event.target.value))} className="mt-2 block w-full rounded-lg border-slate-300 disabled:bg-slate-100" /><InputError message={durationForm.errors.break_after_session} className="mt-1" /></label>
                            </div>
                            <p className="mt-3 text-xs text-slate-500">Mulai 06:30, selesai paling lambat 16:30. Jadwal mendatang ikut diperbarui saat disimpan. Khusus Jumat, sesi 3 ditiadakan untuk salat Jumat; jam sesi berikutnya tetap.</p>
                            {configuredMinutes > 600 && <p role="alert" className="mt-2 text-sm text-rose-600">Total sesi dan istirahat melebihi jam operasional.</p>}
                            {durationForm.data.break_minutes > 0 && durationForm.data.break_after_session >= durationForm.data.session_count && <p role="alert" className="mt-2 text-sm text-rose-600">Tempatkan istirahat sebelum sesi terakhir.</p>}
                            <div className="mt-3 flex gap-2 text-xs"><button type="button" onClick={() => setPreviewFriday(false)} aria-pressed={!previewFriday} className={`rounded-lg px-3 py-2 ${!previewFriday ? 'bg-indigo-100 text-indigo-800' : 'bg-slate-100 text-slate-600'}`}>Senin–Kamis</button><button type="button" onClick={() => setPreviewFriday(true)} aria-pressed={previewFriday} className={`rounded-lg px-3 py-2 ${previewFriday ? 'bg-indigo-100 text-indigo-800' : 'bg-slate-100 text-slate-600'}`}>Jumat</button></div>
                            <div className="mt-3 space-y-1 rounded-lg bg-slate-50 p-3 text-xs text-slate-600" aria-label="Pratinjau sesi">
                                {previewSlots.map((slot) => <div key={slot.number}>{previewFriday && fridayExcludedSessions.includes(slot.number) ? <p className="py-1 font-semibold text-amber-700">Salat Jumat · Sesi {slot.number} ditiadakan ({slot.label})</p> : <p>Sesi {slot.number}: {slot.label}</p>}{durationForm.data.break_minutes > 0 && slot.number === durationForm.data.break_after_session && slot.number < durationForm.data.session_count && <p className="py-1 font-semibold text-amber-700">Istirahat {durationForm.data.break_minutes} menit</p>}</div>)}
                            </div>
                            <button disabled={durationForm.processing || configuredMinutes > 600 || (durationForm.data.break_minutes > 0 && durationForm.data.break_after_session >= durationForm.data.session_count)} className="mt-3 rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{durationForm.processing ? 'Menyimpan...' : 'Simpan sesi dan istirahat'}</button></form><form onSubmit={(event) => { event.preventDefault(); thresholdForm.patch(route('schedules.thresholds.update'), { preserveScroll: true }); }} className="rounded-xl border border-slate-200 p-4"><p className="text-sm font-medium text-slate-700">Ambang warna tanggal</p><div className="mt-2 grid grid-cols-2 gap-3"><label className="text-xs text-slate-600">Hijau sampai (%)<input type="number" min={1} max={98} value={thresholdForm.data.green_threshold} onChange={(event) => thresholdForm.setData('green_threshold', Number(event.target.value))} className="mt-1 block w-full rounded-lg border-slate-300" /></label><label className="text-xs text-slate-600">Kuning sampai (%)<input type="number" min={2} max={99} value={thresholdForm.data.yellow_threshold} onChange={(event) => thresholdForm.setData('yellow_threshold', Number(event.target.value))} className="mt-1 block w-full rounded-lg border-slate-300" /></label></div><InputError message={thresholdForm.errors.green_threshold || thresholdForm.errors.yellow_threshold} className="mt-1" /><p className="mt-1 text-xs text-slate-500">Di atas batas kuning menjadi merah; 100% tetap abu-abu.</p><button disabled={thresholdForm.processing} className="mt-3 rounded-lg bg-orange-500 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{thresholdForm.processing ? 'Menyimpan...' : 'Simpan warna'}</button></form></div></section>
                <form onSubmit={(event) => { event.preventDefault(); specialDaysForm.patch(route('schedules.special-days.update'), { preserveScroll: true }); }} className="mx-4 mb-6 rounded-xl border border-slate-200 p-4 sm:mx-6">
                    <h3 className="font-semibold text-slate-800">Hari khusus</h3>
                    <p className="mt-2 text-sm text-slate-500">Pada tanggal ini, hanya paket yang dicentang yang boleh mengambil sesi. Periode paket, hari operasional, dan kapasitas tetap berlaku. Hapus aturan untuk mengembalikan tanggal ke pengaturan biasa.</p>
                    <p className="mt-2 text-xs text-slate-500">Aturan yang berbenturan dengan booking yang belum berakhir tidak dapat disimpan. Sesuaikan booking atau izinkan paket terkait terlebih dahulu.</p>
                    <InputError message={specialDayErrors.special_days} className="mt-2" />
                    <div className="mt-4 space-y-4">
                        {specialDaysForm.data.special_days.map((day, index) => (
                            <div key={index} className="rounded-lg border border-slate-200 p-3">
                                <div className="flex items-end gap-3">
                                    <label className="flex-1 text-sm font-medium text-slate-700">Tanggal khusus
                                        <input type="date" required value={day.date} onChange={(event) => updateSpecialDay(index, { date: event.target.value })} className="mt-1 block w-full rounded-lg border-slate-300" />
                                    </label>
                                    <button type="button" onClick={() => specialDaysForm.setData('special_days', specialDaysForm.data.special_days.filter((_, i) => i !== index))} className="rounded-lg border px-3 py-2 text-sm text-rose-600">Hapus</button>
                                </div>
                                <InputError message={specialDayErrors[`special_days.${index}.date`]} className="mt-1" />
                                <fieldset className="mt-3">
                                    <legend className="text-sm font-medium text-slate-700">Paket yang diizinkan</legend>
                                    <div className="mt-2 max-h-48 space-y-2 overflow-y-auto">
                                        {assessments.map((assessment) => (
                                            <label key={assessment.id} className="flex items-center gap-2 text-sm text-slate-700">
                                                <input type="checkbox" checked={day.assessment_ids.includes(assessment.id)} onChange={(event) => updateSpecialDay(index, { assessment_ids: event.target.checked ? [...day.assessment_ids, assessment.id] : day.assessment_ids.filter((id) => id !== assessment.id) })} className="rounded border-slate-300 text-indigo-600" />
                                                {assessment.title} · Kelas {assessment.grade_level}
                                            </label>
                                        ))}
                                        {day.assessment_ids.filter((id) => !assessments.some((assessment) => assessment.id === id)).map((id) => (
                                            <label key={id} className="flex items-center gap-2 text-sm text-slate-500"><input type="checkbox" checked onChange={() => updateSpecialDay(index, { assessment_ids: day.assessment_ids.filter((value) => value !== id) })} className="rounded border-slate-300" />Paket #{id} (tidak dipublikasikan)</label>
                                        ))}
                                        {assessments.length === 0 && <p className="text-sm text-slate-500">Belum ada paket Try Out Bersama yang dipublikasikan.</p>}
                                    </div>
                                </fieldset>
                                <InputError message={specialDayErrors[`special_days.${index}.assessment_ids`]} className="mt-1" />
                                {Object.entries(specialDayErrors).filter(([key]) => key.startsWith(`special_days.${index}.assessment_ids.`)).map(([key, message]) => <InputError key={key} message={message} className="mt-1" />)}
                            </div>
                        ))}
                    </div>
                    <div className="mt-4 flex flex-wrap gap-3">
                        <button type="button" onClick={() => specialDaysForm.setData('special_days', [...specialDaysForm.data.special_days, { date: '', assessment_ids: [] }])} className="rounded-lg border border-indigo-200 px-4 py-2.5 text-sm font-semibold text-indigo-700">Tambah hari khusus</button>
                        <button disabled={specialDaysForm.processing} className="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{specialDaysForm.processing ? 'Menyimpan...' : 'Simpan hari khusus'}</button>
                    </div>
                </form>
            </Modal>}
            <Modal show={!canChooseNpsn && bookingModalOpen} maxWidth={addScheduleModalOpen ? 'lg' : '7xl'} closeable={!processing} onClose={() => { setBookingModalOpen(false); setAddScheduleModalOpen(false); }}>
                {!addScheduleModalOpen ? <>
                    <div className="sticky top-0 z-20 flex items-start justify-between gap-4 rounded-t-lg border-b border-slate-200 bg-white px-6 py-5">
                        <div><DialogTitle className="text-lg font-bold text-slate-900">Ambil Jadwal</DialogTitle><p className="mt-1 text-sm text-slate-500">Pilih paket, tanggal, dan sesi untuk sekolah.</p></div>
                        <button type="button" onClick={() => setBookingModalOpen(false)} aria-label="Tutup popup ambil jadwal" className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-xl text-slate-500 hover:bg-slate-100">×</button>
                    </div>
                    <div className="space-y-6 p-4 sm:p-6">
                <section className="toa-panel rounded-2xl border border-indigo-200 bg-white p-6 shadow-sm">
                    <h2 className="font-semibold text-slate-900">1. Pilih paket Try Out Bersama</h2>
                    <p className="mt-1 text-sm text-slate-500">Pilih paket, lalu tanggal dan sesi yang diizinkan. Kapasitas sesi tetap dihitung bersama seluruh paket.</p>
                    <label className="mt-4 block text-sm font-medium text-slate-700">Paket ujian
                        <select value={data.assessment_id || ''} onChange={(event) => selectAssessment(Number(event.target.value))} className="mt-1 block w-full rounded-lg border-slate-300">
                            <option value="">Pilih paket terlebih dahulu</option>
                            {assessments.map((assessment) => <option key={assessment.id} value={assessment.id}>{assessment.title} · Kelas {assessment.grade_level}</option>)}
                        </select>
                    </label>
                    <InputError message={errors.assessment_id} className="mt-1" />
                    {selectedAssessment && <div className="mt-3 rounded-lg bg-indigo-50 p-3 text-sm text-indigo-800">
                        <p>Periode: {selectedAssessment.starts_at ? new Date(selectedAssessment.starts_at).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' }) : 'Tanpa batas mulai'} — {selectedAssessment.ends_at ? new Date(selectedAssessment.ends_at).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' }) : 'Tanpa batas akhir'}.</p>
                        <p className="mt-1">{selectedAssessment.allowed_schedule_dates?.length ? `Rentang tanggal sesi: ${new Date(`${selectedAssessment.allowed_schedule_dates[0]}T00:00:00`).toLocaleDateString('id-ID')} – ${new Date(`${selectedAssessment.allowed_schedule_dates.at(-1)}T00:00:00`).toLocaleDateString('id-ID')}.` : 'Semua hari operasional dalam periode paket dapat dipilih.'}</p>
                        <p className="mt-1">Setiap siswa hanya dapat mengerjakan paket ini satu kali.</p>
                    </div>}
                </section>
                {selectedAssessment && (
                <section className="grid gap-4 sm:grid-cols-3">
                    <div className="toa-panel rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><p className="text-sm text-slate-500">Jam operasional</p><p className="mt-2 text-xl font-bold text-slate-900">06:30–16:30</p><p className="mt-1 text-xs text-slate-500">{slots.length} sesi · {capacity.sessionDurationMinutes} menit/sesi</p>{capacity.breakMinutes > 0 && <p className="mt-1 text-xs text-amber-700">Istirahat {capacity.breakMinutes} menit setelah sesi {capacity.breakAfterSession}</p>}</div>
                    <div className="toa-panel rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><p className="text-sm text-slate-500">Kapasitas per sesi</p><p className="mt-2 text-xl font-bold text-emerald-700">{capacity.studentsPerSession.toLocaleString('id-ID')} siswa</p><p className="mt-1 text-xs text-slate-500">Akumulasi kuota yang dipesan sekolah</p></div>
                    <div className="toa-panel rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><p className="text-sm text-slate-500">Kapasitas mingguan</p><p className="mt-2 text-xl font-bold text-indigo-700">{capacity.weekly.toLocaleString('id-ID')} siswa</p><p className="mt-1 text-xs text-slate-500">Senin–Kamis {slots.length} sesi · Jumat {slots.filter((slot) => !fridayExcludedSessions.includes(slot.number)).length} sesi; di luar hari libur</p></div>
                </section>
                )}





                {selectedAssessment && scheduleAvailability}


                    </div>
                </> : (
                <form onSubmit={submit}>
                    <div className="border-b border-slate-200 px-6 py-5">
                        <div className="flex items-start justify-between gap-4">
                            <div><DialogTitle className="text-lg font-bold text-slate-900">3. Tentukan jumlah peserta</DialogTitle><p className="mt-1 text-sm text-slate-500">Tentukan jumlah siswa yang akan mengerjakan bersamaan pada sesi ini.</p></div>
                            <button type="button" onClick={() => { setBookingModalOpen(false); setAddScheduleModalOpen(false); }} disabled={processing} className="rounded-lg p-1 text-xl leading-none text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Tutup popup">×</button>
                        </div>
                    </div>
                    <div className="space-y-4 px-6 py-5">
                        <div className="grid grid-cols-2 gap-3 rounded-xl bg-orange-50 p-4 text-sm">
                            <div><p className="text-xs text-slate-500">Tanggal</p><p className="mt-1 font-semibold text-slate-900">{new Date(`${data.scheduled_date}T00:00:00`).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</p></div>
                            <div><p className="text-xs text-slate-500">Sesi</p><p className="mt-1 font-semibold text-slate-900">Sesi {data.session_number} · {modalSlot?.label} WIB</p></div>
                        </div>
                        {modalSessionStarted && <p role="status" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Sesi sudah berlangsung. Waktu pengerjaan mengikuti sisa sesi, maksimal {Math.ceil((modalEndsAt - currentTime) / 60000)} menit dan berakhir pukul {modalSlot?.label.split('–')[1]} WIB.</p>}
                        {modalSessionEnded && <p role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">Sesi sudah berakhir. Tutup formulir dan pilih sesi lain.</p>}
                        <InputError message={errors.scheduled_date || errors.session_number} />
                        <div className="rounded-lg bg-indigo-50 p-3 text-sm font-semibold text-indigo-800">{selectedAssessment?.title} · Kelas {selectedAssessment?.grade_level}</div>
                        {canChooseNpsn && <label className="block text-sm font-medium text-slate-700">NPSN tujuan<input type="text" inputMode="numeric" maxLength={8} list="registered-school-npsn-modal" value={data.school_npsn} onChange={(event) => setData('school_npsn', event.target.value.replace(/\D/g, '').slice(0, 8))} placeholder="8 digit NPSN" className="mt-1 block w-full rounded-lg border-slate-300 font-mono" /><datalist id="registered-school-npsn-modal">{schools.map((school) => <option key={school.npsn} value={school.npsn}>{school.name}</option>)}</datalist><InputError message={errors.school_npsn} className="mt-1" /></label>}
                        {!canChooseNpsn && <div className="rounded-lg bg-indigo-50 px-4 py-3 text-sm text-indigo-800">NPSN sekolah: <strong className="font-mono">{schoolNpsn}</strong></div>}
                        {!canChooseNpsn && selectedQuota && <div className="space-y-2 rounded-lg bg-indigo-50 p-4 text-sm text-indigo-900">
                            <p>Sisa alokasi sekolah untuk paket ini: <strong>{selectedQuota.remaining.toLocaleString('id-ID')} siswa</strong> dari {selectedQuota.limit.toLocaleString('id-ID')}.</p>
                            <p>Sudah dialokasikan ke sesi: {selectedQuota.reserved.toLocaleString('id-ID')} siswa · Murid aktif kelas {selectedAssessment?.grade_level}: {selectedQuota.active_students.toLocaleString('id-ID')}.</p>
                            {selectedQuota.active_students === 0 && <><p>Belum ada murid aktif sesuai kelas paket. Tambahkan murid terlebih dahulu.</p><Link href={route('school.students.index')} className="inline-block rounded-lg bg-indigo-600 px-4 py-2 font-semibold text-white">Tambah murid</Link></>}
                            {exceedsSchoolQuota && <><p>Kuota tidak cukup untuk menambah sesi ini. Ajukan tambahan kuota peserta kepada admin.</p><Link href={route('schedules.quota.index', { assessment_id: data.assessment_id })} className="font-semibold underline">Ajukan tambahan kuota</Link></>}
                        </div>}
                        <p className="text-sm text-slate-700">Sisa kapasitas sesi untuk semua sekolah: <strong>{sharedSessionRemaining.toLocaleString('id-ID')} siswa</strong>.</p>
                        <div>
                            <label htmlFor="booking-student-count" className="block text-sm font-medium text-slate-700">Jumlah peserta pada sesi ini</label>
                            <p id="booking-student-count-hint" className="mt-1 text-sm text-slate-600">Sesuaikan dengan perangkat siap pakai di sekolah. Jika tersedia 30 perangkat, isi paling banyak 30 siswa. Jadwalkan siswa lainnya pada sesi berikutnya.</p>
                            <input id="booking-student-count" aria-describedby="booking-student-count-hint" autoFocus required type="text" inputMode="numeric" pattern="[0-9]*" maxLength={6} value={data.student_count || ''} onChange={(event) => setData('student_count', Number(event.target.value.replace(/\D/g, '').slice(0, 6)))} placeholder="Contoh: 30" className="mt-2 block w-full rounded-lg border-slate-300" />
                            <InputError message={errors.student_count || (exceedsSessionCapacity ? 'Kurangi jumlah peserta atau pilih sesi lain yang masih memiliki kapasitas.' : undefined)} className="mt-1" />
                        </div>
                    </div>
                    <div className="flex justify-end gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4">
                        <button type="button" onClick={() => setAddScheduleModalOpen(false)} disabled={processing} className="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Kembali pilih sesi</button>
                        <button disabled={processing || modalSessionEnded || data.student_count < 1 || exceedsSchoolQuota || exceedsSessionCapacity} className="rounded-lg bg-orange-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-orange-600 disabled:opacity-50">{processing ? 'Menyimpan...' : 'Tambah sesi'}</button>
                    </div>
                </form>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
