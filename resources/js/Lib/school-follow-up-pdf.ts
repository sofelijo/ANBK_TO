import { jsPDF } from 'jspdf';
import { autoTable } from 'jspdf-autotable';

type PdfSchool = {
    npsn: string; name: string; subdistrict: string; ownership?: string | null;
    primary_quota: number; students_count: number; session_count: number;
    status: string; status_label: string; missing: number; action: string; row_number?: number;
    quotas: { assessment_id: number; reserved: number; primary: number; missing: number; additional: number }[];
};
export type SchoolFollowUpPdfInput = {
    rows: PdfSchool[];
    assessments: { id: number; title: string }[];
    filters: { search: string; subdistrict: string; status: string; school_type: string };
    statuses: Record<string, string>;
    includedStatuses: string[];
    pagination: { current_page: number; last_page: number; from: number | null; to: number | null; total: number };
    directorySyncedAt: string | null;
    portalUrl: string;
    now?: Date;
};
const number = (value: number) => value.toLocaleString('id-ID');
const text = (value: string) => value.replace(/[\u2010-\u2015]/g, '-').replace(/\u00a0/g, ' ');
const time = (value: Date) => text(value.toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', dateStyle: 'long', timeStyle: 'short' })) + ' WIB';
const ownershipLabel = (value?: string | null) => value === 'negeri' ? 'Negeri' : value === 'swasta' ? 'Swasta' : 'Status belum tersedia';

export function createSchoolFollowUpPdf(input: SchoolFollowUpPdfInput): jsPDF {
    if (input.rows.length === 0) throw new Error('Tidak ada baris yang dipilih untuk PDF.');
    const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a3', compress: true });
    const now = input.now ?? new Date();
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const margin = 12;
    const pageLabel = `Halaman tabel ${input.pagination.current_page}/${input.pagination.last_page}`;
    doc.setProperties({ title: 'Analisis Sekolah SD - TOA', subject: pageLabel, author: 'TOA - Try Out Adaptif' });
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(10);
    doc.setTextColor('#047857');
    doc.text('TOA | TRY OUT ADAPTIF', margin, 13);
    doc.setTextColor('#0f172a');
    doc.setFontSize(17);
    doc.text('Analisis Sekolah SD', margin, 22);
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(9);
    doc.setTextColor('#475569');
    let y = 29;
    const line = (value: string) => {
        const lines: string[] = doc.splitTextToSize(text(value), pageWidth - margin * 2);
        doc.text(lines, margin, y);
        y += lines.length * 4.3 + 1;
    };
    line(`${pageLabel} | Rentang baris tabel ${input.pagination.from ?? 0}-${input.pagination.to ?? 0} dari ${number(input.pagination.total)} SD | PDF memuat ${number(input.rows.length)} SD terpilih`);
    line(`Jenis sekolah: ${input.filters.school_type === 'all' ? 'Semua' : ownershipLabel(input.filters.school_type)} | Kecamatan: ${input.filters.subdistrict || 'Semua'} | Pencarian: ${input.filters.search || 'Semua sekolah'}`);
    line(`Progres pada halaman: ${input.statuses[input.filters.status] || 'Semua progres'} | Checklist PDF: ${input.includedStatuses.map(key => input.statuses[key]).join(', ')}`);
    line(`Paket: ${input.assessments.map(item => item.title).join(', ')}`);
    line(`Kekurangan kuota pada baris PDF: ${number(input.rows.reduce((sum, row) => sum + row.missing, 0))} tempat peserta | Diunduh ${time(now)}`);
    if (input.directorySyncedAt) line(`Direktori SD ASKA: ${time(new Date(input.directorySyncedAt))}`);
    line('Kuota utama dihitung per paket dari siswa aktif kelas 6. Kelebihan satu paket tidak menutup kekurangan paket lain.');
    const missingColumn = 7 + input.assessments.length;
    const widths = [10, 24, 64, 32, 42, 18, 18, ...input.assessments.map(() => 42), 28, 60];
    const body = input.rows.map((row, index) => [
        String(row.row_number ?? (input.pagination.from ?? 1) + index), row.npsn,
        `${row.name}\n${ownershipLabel(row.ownership)}`, row.subdistrict || '-', row.status_label,
        `${number(row.primary_quota)}\n${number(row.students_count)} diinput`, number(row.session_count),
        ...input.assessments.map(assessment => {
            const quota = row.quotas.find(item => item.assessment_id === assessment.id);
            if (!quota) return '-';
            return `${number(quota.reserved)} / ${number(quota.primary)}`
                + (quota.missing > 0 ? `\nKurang ${number(quota.missing)}` : '')
                + (quota.additional > 0 ? `\nTambahan: ${number(quota.additional)}` : '');
        }),
        number(row.missing), row.action,
    ].map(text));
    autoTable(doc, {
        startY: y + 1,
        head: [['No.', 'NPSN', 'Sekolah', 'Kecamatan', 'Progres', 'Siswa', 'Jumlah sesi', ...input.assessments.map(item => `Kuota ${item.title}`), 'Kuota utama kurang', 'Tindak lanjut']],
        body,
        theme: 'grid', tableWidth: 'wrap', rowPageBreak: 'avoid', showHead: 'everyPage',
        margin: { left: margin, right: margin, top: 23, bottom: 17 },
        horizontalPageBreak: true, horizontalPageBreakRepeat: [0, 1, 2],
        styles: { font: 'helvetica', fontSize: 8.5, cellPadding: 2, overflow: 'linebreak', valign: 'top', lineColor: '#e2e8f0', lineWidth: 0.15, textColor: '#334155' },
        headStyles: { fillColor: '#e2e8f0', textColor: '#0f172a', fontStyle: 'bold', fontSize: 8.5 },
        alternateRowStyles: { fillColor: '#f8fafc' },
        columnStyles: Object.fromEntries(widths.map((width, index) => [index, { cellWidth: width, ...(index >= 5 && index <= missingColumn ? { halign: 'right' as const } : {}) }])),
        willDrawPage: data => {
            if (data.pageNumber > 1) {
                doc.setFont('helvetica', 'bold'); doc.setFontSize(10); doc.setTextColor('#0f172a');
                doc.text('TOA - Analisis Sekolah SD', margin, 12);
                doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor('#64748b');
                doc.text(`${pageLabel} - lanjutan`, margin, 18);
            }
        },
        didParseCell: data => {
            if (data.section === 'body' && data.column.index === 4) {
                const complete = input.rows[data.row.index].status === 'complete';
                data.cell.styles.textColor = complete ? '#047857' : '#92400e';
                data.cell.styles.fontStyle = 'bold';
            }
            if (data.section === 'body' && data.column.index === missingColumn + 1 && input.rows[data.row.index].status === 'not_registered') {
                data.cell.styles.textColor = '#4338ca';
            }
            if (data.section === 'body' && data.column.index === missingColumn && input.rows[data.row.index].missing > 0) {
                data.cell.styles.fillColor = '#fffbeb'; data.cell.styles.textColor = '#92400e'; data.cell.styles.fontStyle = 'bold';
            }
        },
        didDrawCell: data => {
            if (data.section === 'body' && data.column.index === missingColumn + 1 && input.rows[data.row.index].status === 'not_registered') {
                doc.link(data.cell.x, data.cell.y, data.cell.width, data.cell.height, { url: input.portalUrl });
            }
        },
    });
    const pages = doc.getNumberOfPages();
    for (let page = 1; page <= pages; page++) {
        doc.setPage(page); doc.setDrawColor('#e2e8f0');
        doc.line(margin, pageHeight - 13, pageWidth - margin, pageHeight - 13);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor('#64748b');
        doc.text(`${pageLabel} | ${input.rows.length} SD sesuai filter dan checklist PDF`, margin, pageHeight - 8);
        doc.text(`PDF ${page}/${pages}`, pageWidth - margin, pageHeight - 8, { align: 'right' });
    }
    return doc;
}
