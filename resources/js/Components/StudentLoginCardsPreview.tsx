import ApplicationLogo from '@/Components/ApplicationLogo';
import { useEffect, useRef } from 'react';
import { createPortal } from 'react-dom';

export type StudentLoginCard = {
    id: number;
    name: string;
    nisn: string;
    password: string;
    school_name: string;
};

export default function StudentLoginCardsPreview({ cards, loginUrl, onClose }: {
    cards: StudentLoginCard[];
    loginUrl: string;
    onClose: () => void;
}) {
    const closeButton = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        const previousOverflow = document.body.style.overflow;
        document.body.classList.add('student-login-cards-print-active');
        document.body.style.overflow = 'hidden';
        closeButton.current?.focus();
        return () => {
            document.body.classList.remove('student-login-cards-print-active');
            document.body.style.overflow = previousOverflow;
            previousFocus?.focus();
        };
    }, []);

    const rows = Array.from({ length: Math.ceil(cards.length / 2) }, (_, index) => cards.slice(index * 2, index * 2 + 2));

    return createPortal(<div className="student-login-cards-preview" role="dialog" aria-modal="true" aria-labelledby="login-cards-title" onKeyDown={event => {
        if (event.key === 'Escape') onClose();
        if (event.key === 'Tab') {
            const buttons = event.currentTarget.querySelectorAll('button');
            if (event.shiftKey && document.activeElement === buttons[0]) {
                event.preventDefault(); buttons[buttons.length - 1]?.focus();
            } else if (!event.shiftKey && document.activeElement === buttons[buttons.length - 1]) {
                event.preventDefault(); buttons[0]?.focus();
            }
        }
    }}>
        <style>{`
            .student-login-cards-preview { position: fixed; inset: 0; z-index: 100; overflow: auto; background: #e2e8f0; color: #0f172a; font-family: Arial, sans-serif; }
            .login-cards-toolbar { position: sticky; top: 0; z-index: 1; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; padding: 16px 24px; background: white; border-bottom: 1px solid #cbd5e1; }
            .login-cards-toolbar h2 { font-size: 18px; font-weight: 700; }
            .login-cards-toolbar p { margin-top: 4px; font-size: 13px; color: #475569; }
            .login-cards-toolbar button { border: 1px solid #cbd5e1; border-radius: 8px; padding: 10px 16px; font-size: 14px; font-weight: 600; }
            .login-cards-toolbar .login-cards-print { background: #047857; color: white; border-color: #047857; }
            .login-cards-sheet { width: 184mm; margin: 24px auto; }
            .login-card-row { display: flex; align-items: stretch; gap: 4mm; margin-bottom: 4mm; break-inside: avoid; page-break-inside: avoid; }
            .student-login-card { box-sizing: border-box; flex: 0 0 90mm; min-height: 50mm; padding: 3mm; border: 1px dashed #64748b; background: white; overflow-wrap: anywhere; break-inside: avoid; page-break-inside: avoid; }
            .login-card-brand { display: flex; align-items: center; gap: 2mm; padding-bottom: 1.5mm; border-bottom: 1px solid #cbd5e1; }
            .login-card-brand svg { width: 7mm; height: 7mm; flex-shrink: 0; }
            .login-card-brand strong { display: block; font-size: 10pt; line-height: 1.2; }
            .login-card-brand span { display: block; font-size: 7pt; line-height: 1.2; }
            .login-card-school { margin-top: 1.5mm; font-size: 7pt; line-height: 1.2; }
            .login-card-name-label { margin-top: 1mm; font-size: 7pt; line-height: 1.2; }
            .login-card-name { margin-top: 1mm; font-size: 10pt; line-height: 1.2; font-weight: 700; }
            .login-card-credentials { display: grid; grid-template-columns: 19mm minmax(0, 1fr); gap: 1mm 2mm; margin-top: 2mm; font-size: 10pt; line-height: 1.2; }
            .login-card-credentials dd { font-family: ui-monospace, monospace; font-weight: 700; white-space: pre-wrap; }
            .login-card-instruction { margin-top: 2mm; font-size: 7pt; line-height: 1.3; }
            @media screen and (max-width: 720px) {
                .login-cards-sheet { width: auto; margin: 16px; }
                .login-card-row { flex-direction: column; }
                .student-login-card { flex: none; width: 100%; }
                .login-cards-toolbar { padding: 16px; }
            }
            @media print {
                @page { size: A4 portrait; margin: 10mm; }
                body.student-login-cards-print-active { overflow: visible !important; margin: 0 !important; background: white !important; }
                body.student-login-cards-print-active > :not(.student-login-cards-preview) { display: none !important; }
                .student-login-cards-preview { position: static; overflow: visible; background: white; }
                .login-cards-toolbar { display: none !important; }
                .login-cards-sheet { margin: 0 auto; }
                .student-login-card { print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            }
        `}</style>
        <div className="login-cards-toolbar">
            <div><h2 id="login-cards-title">Kartu login siswa</h2><p>{cards.length} kartu. Kertas A4, skala 100%, tanpa header dan footer browser. Potong mengikuti garis putus-putus.</p></div>
            <div className="flex gap-2"><button ref={closeButton} type="button" onClick={onClose}>Tutup</button><button type="button" className="login-cards-print" onClick={() => window.print()}>Cetak kartu</button></div>
        </div>
        <div className="login-cards-sheet">{rows.map((row, index) => <div key={index} className="login-card-row">{row.map(card => <article key={card.id} className="student-login-card">
            <div className="login-card-brand"><ApplicationLogo aria-hidden="true" /><div><strong>TOA</strong><span>Kartu login Try Out Adaptif</span></div></div>
            <p className="login-card-school">{card.school_name}</p>
            <p className="login-card-name-label">Nama siswa</p>
            <p className="login-card-name">{card.name}</p>
            <dl className="login-card-credentials"><dt>NISN</dt><dd>{card.nisn}</dd><dt>Password</dt><dd>{card.password}</dd></dl>
            <p className="login-card-instruction">Buka {loginUrl}. Pilih Siswa, lalu isi NISN dan password.<br />Simpan kartu ini untuk login saat try out.</p>
        </article>)}</div>)}</div>
    </div>, document.body);
}
