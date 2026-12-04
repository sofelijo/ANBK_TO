import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { useState } from 'react';

type Props = { start: string; end: string; min?: string; max?: string; maxDays?: number; onChange: (start: string, end: string) => void };

const dateObject = (value: string) => new Date(`${value}T00:00:00Z`);
const dateKey = (value: Date) => value.toISOString().slice(0, 10);
const displayDate = (value: string) => dateObject(value).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
const moveMonth = (month: string, offset: number) => {
    const date = dateObject(month);
    date.setUTCMonth(date.getUTCMonth() + offset);
    return dateKey(date);
};

export default function AssessmentDatePicker(props: Props) {
    const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });
    const initialDate = props.start || props.min || today;
    const [month, setMonth] = useState(`${initialDate.slice(0, 7)}-01`);
    const [start, setStart] = useState(props.start);
    const [end, setEnd] = useState(props.end);
    const [hover, setHover] = useState('');

    const resetDraft = () => {
        setStart(props.start);
        setEnd(props.end);
        setMonth(`${initialDate.slice(0, 7)}-01`);
        setHover('');
    };
    const chooseDate = (date: string) => {
        const nextStart = !start || end ? date : date < start ? date : start;
        const nextEnd = !start || end || date === start ? '' : date < start ? start : date;
        setStart(nextStart);
        setEnd(nextEnd);
        const length = nextEnd ? Math.round((dateObject(nextEnd).getTime() - dateObject(nextStart).getTime()) / 86400000) + 1 : 0;
        if (!props.maxDays || length <= props.maxDays) props.onChange(nextStart, nextEnd);
    };
    const daysSelected = start && end ? Math.round((dateObject(end).getTime() - dateObject(start).getTime()) / 86400000) + 1 : 0;
    const tooLong = !!props.maxDays && daysSelected > props.maxDays;

    return <Popover className="relative min-w-0">
        <PopoverButton type="button" onClick={resetDraft} className="flex min-h-14 w-full items-center gap-3 rounded-xl border border-slate-300 bg-white px-4 py-3 text-left shadow-sm hover:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-5 w-5 shrink-0 text-indigo-600" aria-hidden="true"><path d="M8 2v4m8-4v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z" /></svg>
            {<span className="grid min-w-0 flex-1 grid-cols-[1fr_auto_1fr] items-center gap-3">
                <span><span className="block text-xs text-slate-500">Tanggal mulai</span><span className="block text-sm font-semibold text-slate-900">{props.start ? displayDate(props.start) : 'Pilih tanggal'}</span></span>
                <span aria-hidden="true" className="text-slate-400">→</span>
                <span><span className="block text-xs text-slate-500">Tanggal selesai</span><span className="block text-sm font-semibold text-slate-900">{props.end ? displayDate(props.end) : 'Pilih tanggal'}</span></span>
            </span>}
        </PopoverButton>
        <PopoverPanel anchor="bottom end" className="z-50 mt-2 max-h-[min(85vh,42rem)] w-[calc(100vw-2rem)] max-w-[42rem] overflow-auto rounded-2xl border border-slate-200 bg-white p-4 shadow-xl [--anchor-gap:8px] sm:p-5">
            {({ close }) => <>
                <div className="mb-4 flex items-center justify-between gap-3">
                    <button type="button" aria-label="Bulan sebelumnya" onClick={() => setMonth(moveMonth(month, -1))} className="h-9 w-9 rounded-full border border-slate-200 text-lg text-slate-700 hover:bg-slate-100">‹</button>
                    <p className="text-sm font-semibold text-slate-900">{end ? `${daysSelected} hari terpilih` : start ? 'Pilih tanggal akhir untuk memblok rentang' : 'Pilih tanggal awal'}</p>
                    <button type="button" aria-label="Bulan berikutnya" onClick={() => setMonth(moveMonth(month, 1))} className="h-9 w-9 rounded-full border border-slate-200 text-lg text-slate-700 hover:bg-slate-100">›</button>
                </div>
                <div className="grid gap-6 sm:grid-cols-2">
                    {[0, 1].map((offset) => {
                        const currentMonth = moveMonth(month, offset);
                        const first = dateObject(currentMonth);
                        const padding = (first.getUTCDay() + 6) % 7;
                        const days = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate();
                        return <div key={currentMonth} className={offset ? 'hidden sm:block' : ''}>
                            <h4 className="mb-3 text-center text-sm font-semibold capitalize text-slate-900">{first.toLocaleDateString('id-ID', { month: 'long', year: 'numeric', timeZone: 'UTC' })}</h4>
                            <div className="mb-2 grid grid-cols-7 text-center text-xs font-medium text-slate-400">{['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'].map((day) => <span key={day}>{day}</span>)}</div>
                            <div className="grid grid-cols-7 gap-y-1" onMouseLeave={() => setHover('')}>
                                {Array.from({ length: 42 }, (_, index) => {
                                    const day = index - padding + 1;
                                    if (day < 1 || day > days) return <span key={index} />;
                                    const date = `${currentMonth.slice(0, 7)}-${String(day).padStart(2, '0')}`;
                                    const selected = date === start || date === end;
                                    const rangeEnd = end || (hover >= start ? hover : '');
                                    const withinRange = !!start && !!rangeEnd && date > start && date <= rangeEnd;
                                    const shape = start === rangeEnd ? 'rounded-full' : date === start ? 'rounded-l-full' : date === rangeEnd ? 'rounded-r-full' : '';
                                    const disabled = !!props.min && date < props.min || !!props.max && date > props.max;
                                    return <button key={date} type="button" aria-label={displayDate(date)} aria-pressed={selected || withinRange} disabled={disabled} onClick={() => chooseDate(date)} onMouseEnter={() => !disabled && setHover(date)} onFocus={() => !disabled && setHover(date)} className={`min-h-10 ${shape} text-sm transition focus:outline-none focus:ring-2 focus:ring-indigo-400 ${disabled ? 'cursor-not-allowed text-slate-300' : selected ? 'bg-indigo-600 font-bold text-white' : withinRange ? 'bg-indigo-100 font-semibold text-indigo-700' : 'text-slate-700 hover:bg-slate-100'}`}>{day}</button>;
                                })}
                            </div>
                        </div>;
                    })}
                </div>
                <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                    <button type="button" onClick={() => { setStart(''); setEnd(''); setHover(''); props.onChange('', ''); }} className="text-sm font-semibold text-slate-500 hover:underline">Reset pilihan</button>
                    <div className="flex w-full items-center justify-between gap-3 sm:w-auto"><span className="min-w-0 text-xs text-slate-500">{tooLong ? `Maksimal ${props.maxDays} hari` : start && end ? `${displayDate(start)} – ${displayDate(end)}` : 'Klik awal, lalu akhir; semua tanggal di antaranya terblok'}</span>
                        <button type="button" onClick={() => close()} className="min-h-11 shrink-0 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Tutup</button>
                    </div>
                </div>
            </>}
        </PopoverPanel>
    </Popover>;
}
