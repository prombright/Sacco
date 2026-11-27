import type { jsPDF as JsPDF } from 'jspdf'
import { photoSrc } from '@/photos'
import type { Who } from '@/exporters'
import { amountInWords } from '@/receipts'

/**
 * The SACCO's own documents as PDFs: the member card with its QR code, the loan approval letter
 * and the share certificate. Every PDF (these, reports, receipts) puts the SACCO's logo on its
 * letterhead when one has been uploaded, else its initials.
 */

type RGB = [number, number, number]
const SAFFRON: RGB = [238, 169, 15]
const INK: RGB = [21, 24, 33]
const LINE: RGB = [221, 217, 208]
const MUTED: RGB = [120, 113, 108]
const RULE: RGB = [231, 227, 218]

export const brandRgb = (who: Who): RGB => {
  const hex = (who.sacco?.brand_color ?? '#2b35af').replace('#', '')
  return [0, 2, 4].map((i) => parseInt(hex.slice(i, i + 2), 16)) as RGB
}
const initialsOf = (who: Who) => ((who.sacco?.short_name || who.sacco?.name || 'SACCO').replace(/sacco/i, '').trim().slice(0, 2).toUpperCase() || 'S')
const money = (v: string | number) => `${Math.round(Number(v)).toLocaleString('en-US')}`
const longDate = (d: Date | string) => new Date(typeof d === 'string' ? d + 'T00:00:00' : d).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' })

// --- The logo ---------------------------------------------------------------------------------

let logoCache: { url: string; data: string | null; ratio: number } | null = null

/** The uploaded logo as a data URL (and its width/height), or null when there is none */
export async function loadLogo(who: Who): Promise<{ data: string; ratio: number } | null> {
  const url = who.sacco?.logo_url
  if (!url) return null
  if (logoCache?.url === url) return logoCache.data ? { data: logoCache.data, ratio: logoCache.ratio } : null
  try {
    const full = /^(https?:)?\/\//.test(url) || url.startsWith('/') ? url : import.meta.env.BASE_URL + url
    const blob = await (await fetch(full, { credentials: 'same-origin' })).blob()
    const data = await new Promise<string>((resolve, reject) => {
      const r = new FileReader()
      r.onload = () => resolve(String(r.result))
      r.onerror = reject
      r.readAsDataURL(blob)
    })
    const ratio = await new Promise<number>((resolve) => {
      const img = new Image()
      img.onload = () => resolve(img.naturalWidth / (img.naturalHeight || 1))
      img.onerror = () => resolve(1)
      img.src = data
    })
    logoCache = { url, data, ratio }
    return { data, ratio }
  } catch {
    logoCache = { url, data: null, ratio: 1 }
    return null
  }
}

/** The SACCO's mark in a square of `size`: the logo, or initials on its colour */
export function drawMark(doc: JsPDF, who: Who, logo: { data: string; ratio: number } | null, x: number, y: number, size: number, onDark = false) {
  if (logo) {
    const w = logo.ratio >= 1 ? size : size * logo.ratio
    const h = logo.ratio >= 1 ? size / logo.ratio : size
    if (onDark) {
      doc.setFillColor(255, 255, 255)
      doc.roundedRect(x - size * 0.08, y - size * 0.08, size * 1.16, size * 1.16, size * 0.2, size * 0.2, 'F')
    }
    doc.addImage(logo.data, x + (size - w) / 2, y + (size - h) / 2, w, h)
    return
  }
  const brand = brandRgb(who)
  if (onDark) {
    doc.setFillColor(255, 255, 255)
  } else {
    doc.setFillColor(...brand)
  }
  doc.roundedRect(x, y, size, size, size * 0.19, size * 0.19, 'F')
  doc.setTextColor(...(onDark ? brand : ([255, 255, 255] as RGB)))
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(size * 0.85)
  doc.text(initialsOf(who), x + size / 2, y + size * 0.64, { align: 'center' })
}

/** The letterhead used on letters: band, mark, name, slogan. Returns where the content starts. */
/**
 * The letterhead on every PDF the SACCO prints (letters, forms, certificates, reports, receipts):
 * the brand band with its gold edge, the logo, the name and slogan, and a rule under them.
 * `margin` is the page's side margin; `k` scales it down for smaller paper (a receipt on A5).
 * Returns where the content starts.
 */
export function drawLetterhead(doc: JsPDF, who: Who, logo: { data: string; ratio: number } | null, margin = 18, k = 1): number {
  const W = doc.internal.pageSize.getWidth()
  doc.setFillColor(...brandRgb(who))
  doc.rect(0, 0, W, 4 * k, 'F')
  doc.setFillColor(...SAFFRON)
  doc.rect(0, 4 * k, W, 1 * k, 'F')
  drawMark(doc, who, logo, margin, 11 * k, 14 * k)
  doc.setTextColor(...INK)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(14.5 * k)
  doc.text(who.sacco?.name ?? 'SACCO', margin + 18 * k, 17.5 * k)
  if (who.sacco?.slogan) {
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(9 * k)
    doc.setTextColor(...MUTED)
    doc.text(who.sacco.slogan, margin + 18 * k, 22.5 * k)
  }
  doc.setDrawColor(...RULE)
  doc.setLineWidth(0.2)
  doc.line(margin, 30 * k, W - margin, 30 * k)
  return 39 * k
}

/** The footer on every PDF: what it is on the left; when and by whom it was printed (and the page) on the right */
export function drawFooter(doc: JsPDF, who: Who, note: string, margin = 18, page = '', k = 1) {
  const W = doc.internal.pageSize.getWidth()
  const H = doc.internal.pageSize.getHeight()
  doc.setDrawColor(...RULE)
  doc.setLineWidth(0.2)
  doc.line(margin, H - 13 * k, W - margin, H - 13 * k)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(7.5 * k)
  doc.setTextColor(...MUTED)
  doc.text(note, margin, H - 8.5 * k)
  const printed = `Printed ${longDate(new Date())}${who.user ? ` by ${who.user}` : ''}`
  doc.text(page ? `${printed} · ${page}` : printed, W - margin, H - 8.5 * k, { align: 'right' })
}

async function letterhead(doc: JsPDF, who: Who) {
  return drawLetterhead(doc, who, await loadLogo(who)) + 3
}

function footer(doc: JsPDF, who: Who, note: string) {
  drawFooter(doc, who, note)
}

async function newDoc(orientation: 'portrait' | 'landscape' = 'portrait', format: string | number[] = 'a4') {
  const { jsPDF } = await import('jspdf')
  return new jsPDF({ orientation, unit: 'mm', format })
}

// --- The member card --------------------------------------------------------------------------

export interface CardMember {
  full_name: string
  account_no: string | null
  employee_no?: string | null
  joined_on?: string | null
  department?: string | null
  photo_url?: string | null
}

/** A member's photo as a data URL, or null */
async function loadPhoto(url: string | null | undefined): Promise<string | null> {
  const src = photoSrc(url)
  if (!src) return null
  try {
    const res = await fetch(src, { credentials: 'same-origin' })
    if (!res.ok) return null
    const blob = await res.blob()
    return await new Promise<string>((resolve, reject) => {
      const r = new FileReader()
      r.onload = () => resolve(String(r.result))
      r.onerror = reject
      r.readAsDataURL(blob)
    })
  } catch {
    return null
  }
}

/** A card the size of a bank card (front and back), to print and cut, or keep on the phone */
export async function downloadMemberCard(m: CardMember, who: Who) {
  const QR = (await import('qrcode')).default
  const doc = await newDoc('landscape', [85.6, 54])
  const W = 85.6
  const H = 54
  const brand = brandRgb(who)
  const logo = await loadLogo(who)
  const qr = await QR.toDataURL(`${who.sacco?.code ?? 'sacco'}|${m.account_no ?? ''}|${m.full_name}`, { margin: 0, width: 240, color: { dark: '#151821', light: '#ffffff' } })

  // Front
  doc.setFillColor(...brand)
  doc.rect(0, 0, W, 17, 'F')
  doc.setFillColor(...SAFFRON)
  doc.rect(0, 17, W, 0.8, 'F')
  drawMark(doc, who, logo, 4.5, 4, 9, true)
  doc.setTextColor(255, 255, 255)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(9.5)
  doc.text(who.sacco?.name ?? 'SACCO', 17, 8.5)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(6)
  doc.text('MEMBER CARD', 17, 12.5)
  // With a photo, the details move right to make room for it
  const photo = await loadPhoto(m.photo_url)
  const X = photo ? 24 : 5
  if (photo) {
    doc.setDrawColor(...LINE)
    doc.setLineWidth(0.2)
    doc.addImage(photo, 'JPEG', 5, 21.5, 16, 16)
    doc.rect(5, 21.5, 16, 16)
  }
  doc.setTextColor(...INK)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(photo ? 9.5 : 11)
  doc.text(doc.splitTextToSize(m.full_name, photo ? 33 : 52), X, 26)
  const field = (label: string, value: string, y: number) => {
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(5.5)
    doc.setTextColor(...MUTED)
    doc.text(label.toUpperCase(), X, y)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(8)
    doc.setTextColor(...INK)
    doc.text(value, X, y + 3.6)
  }
  field('Account no.', m.account_no ?? '-', 34)
  field('Member since', m.joined_on ? new Date(m.joined_on + 'T00:00:00').toLocaleDateString('en-GB', { month: 'short', year: 'numeric' }) : '-', 43)
  if (m.employee_no) {
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(5.5)
    doc.setTextColor(...MUTED)
    doc.text('EMPLOYEE NO.', photo ? 43 : 32, 43)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(8)
    doc.setTextColor(...INK)
    doc.text(m.employee_no, photo ? 43 : 32, 46.6)
  }
  doc.addImage(qr, 'PNG', W - 27, 23, 23, 23)
  doc.setFillColor(...brand)
  doc.rect(0, H - 2.2, W, 2.2, 'F')

  // Back
  doc.addPage([85.6, 54], 'landscape')
  doc.setFillColor(...brand)
  doc.rect(0, 0, W, 6, 'F')
  doc.setTextColor(...INK)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(7.5)
  doc.text('This card belongs to a member of', 5, 13)
  doc.text(who.sacco?.name ?? 'the SACCO', 5, 17)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(6.5)
  doc.setTextColor(...MUTED)
  doc.text(doc.splitTextToSize('Show it at the SACCO office when you deposit, withdraw or ask about a loan. If found, please return it to the SACCO office.', W - 10), 5, 23)
  doc.setDrawColor(...MUTED)
  doc.line(5, 42, 40, 42)
  doc.line(46, 42, 80.6, 42)
  doc.setFontSize(5.5)
  doc.text("Member's signature", 5, 45)
  doc.text('For the SACCO', 46, 45)
  doc.setFillColor(...SAFFRON)
  doc.rect(0, H - 2.2, W, 2.2, 'F')
  doc.save(`member-card-${m.account_no ?? 'member'}.pdf`)
}

// --- The loan approval letter -----------------------------------------------------------------

export interface LetterLoan {
  loan_no: string
  product_name: string | null
  amount: string
  months: number
  interest_rate_monthly: string
  purpose: string | null
  processing_fee: string
  fee_from_savings?: boolean
  decided_at?: string | null
  disbursed_on: string | null
  borrower_name: string
  borrower_account_no: string | null
  guarantors?: { full_name: string; amount: string; status: string }[]
  installments?: { total?: string; principal: string; interest: string }[]
  /** A top-up: what went to clear the earlier loan */
  settled_amount?: string | null
}

/** The formal letter telling a member their loan is approved, with its terms */
export async function downloadLoanLetter(l: LetterLoan, who: Who) {
  const doc = await newDoc()
  const W = doc.internal.pageSize.getWidth()
  let y = await letterhead(doc, who)
  const cur = who.sacco?.currency ?? 'UGX'
  const amount = Number(l.amount)
  const rate = Number(l.interest_rate_monthly) / 100
  const first = l.installments?.[0]
  const instalment = first ? Number(first.principal) + Number(first.interest) : rate ? (amount * rate) / (1 - (1 + rate) ** -l.months) : amount / l.months
  const cleared = Number(l.settled_amount ?? 0)
  const fee = Number(l.processing_fee)

  doc.setFont('helvetica', 'normal')
  doc.setFontSize(10)
  doc.setTextColor(...INK)
  doc.text(longDate(l.decided_at ? l.decided_at.slice(0, 10) : new Date()), 18, y)
  doc.text(`Our ref: ${l.loan_no}`, W - 18, y, { align: 'right' })
  y += 10
  doc.text(l.borrower_name, 18, y)
  if (l.borrower_account_no) doc.text(`Account no. ${l.borrower_account_no}`, 18, y + 5)
  y += 16
  doc.text(`Dear ${l.borrower_name.split(' ')[0]},`, 18, y)
  y += 9
  doc.setFont('helvetica', 'bold')
  doc.text(`RE: APPROVAL OF YOUR ${(l.product_name ?? 'loan').toUpperCase()} APPLICATION (${l.loan_no})`, 18, y)
  y += 8
  doc.setFont('helvetica', 'normal')
  const para = (text: string) => {
    const lines = doc.splitTextToSize(text, W - 36)
    doc.text(lines, 18, y)
    y += lines.length * 5 + 3
  }
  para(`We are pleased to inform you that your application for a ${l.product_name ?? 'loan'} of ${cur} ${money(amount)} (${amountInWords(amount)} ${cur === 'UGX' ? 'Uganda shillings' : cur} only)${l.purpose ? ` for ${l.purpose.replace(/\.$/, '')}` : ''} has been approved on the following terms:`)

  const { default: autoTable } = await import('jspdf-autotable')
  const rows: [string, string][] = [
    ['Amount of the loan', `${cur} ${money(amount)}`],
    ['Interest', `${l.interest_rate_monthly}% a month on the reducing balance`],
    ['Repayment period', `${l.months} months`],
    ['Monthly instalment', `${cur} ${money(instalment)}`],
    ['Processing fee', fee ? `${cur} ${money(fee)} (${l.fee_from_savings ? 'taken from your savings' : 'taken from the payout'})` : 'None'],
    ...(cleared ? ([['Used to clear your earlier loan', `${cur} ${money(cleared)}`]] as [string, string][]) : []),
    ['Amount you receive', `${cur} ${money(amount - (l.fee_from_savings ? 0 : fee) - cleared)}`],
  ]
  const brand = brandRgb(who)
  autoTable(doc, {
    startY: y,
    margin: { left: 18, right: 18 },
    body: rows,
    theme: 'plain',
    styles: { font: 'helvetica', fontSize: 9.5, cellPadding: 2.2, textColor: INK, lineColor: [231, 227, 218], lineWidth: { bottom: 0.15 } as never },
    columnStyles: { 0: { cellWidth: 60, textColor: MUTED }, 1: { fontStyle: 'bold' } },
    didParseCell: (d) => {
      if (d.row.index === rows.length - 1) d.cell.styles.fillColor = brand.map((v) => Math.round(v + (255 - v) * 0.9)) as RGB
    },
  })
  y = (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY + 8
  const guarantors = (l.guarantors ?? []).filter((g) => g.status === 'accepted')
  if (guarantors.length) para(`Guaranteed by: ${guarantors.map((g) => `${g.full_name} (${cur} ${money(g.amount)})`).join(', ')}.`)
  para('The instalments are deducted from your salary each month through the payroll. You may pay off the loan early at any time, and pay interest only for the months already started. Please collect your cheque from the SACCO office and bring your member card or national ID.')
  para('Thank you for saving with us.')
  y += 4
  doc.text('Yours faithfully,', 18, y)
  y += 22
  doc.setDrawColor(...MUTED)
  doc.line(18, y, 78, y)
  doc.line(W - 78, y, W - 18, y)
  doc.setFontSize(9)
  doc.setTextColor(...MUTED)
  doc.text('Chairperson, Credit Committee', 18, y + 5)
  doc.text('Treasurer / Manager', W - 78, y + 5)
  footer(doc, who, `${who.sacco?.name ?? 'SACCO'} · Loan ${l.loan_no}`)
  doc.save(`loan-approval-${l.loan_no}.pdf`)
}

// --- The loan form ----------------------------------------------------------------------------

/** GET /loans/{id}/form */
export interface LoanForm {
  loan_no: string
  product_name: string | null
  amount: string
  months: number
  interest_rate_monthly: string
  purpose: string | null
  applied_on: string
  approved_on: string | null
  approved_by: string | null
  approved_role: string | null
  disbursed_on: string
  paid_by: string | null
  disbursement_ref: string | null
  processing_fee: string
  fee_from_savings: boolean
  settled_amount: string | null
  borrower: { name: string; account_no: string | null; employee_no: string | null; department: string | null; position: string | null; phone: string | null; email: string | null }
  guarantors: { full_name: string; account_no: string | null; amount: string }[]
  plan: { number: number; due_date: string; principal: string; interest: string; total: string; balance: string }[]
}

/**
 * The loan form the SACCO gives a member once their loan is paid out: addressed to them, with the
 * loan and its terms, who approved and paid it out, and every payment expected, by date.
 */
export async function downloadLoanForm(f: LoanForm, who: Who) {
  const doc = await newDoc()
  const W = doc.internal.pageSize.getWidth()
  const H = doc.internal.pageSize.getHeight()
  const M = 18
  const logo = await loadLogo(who)
  const cur = who.sacco?.currency ?? 'UGX'
  const brand = brandRgb(who)
  const tint = (k: number) => brand.map((v) => Math.round(v + (255 - v) * k)) as RGB
  const amount = Number(f.amount)
  const fee = Number(f.processing_fee)
  const cleared = Number(f.settled_amount ?? 0)
  const interest = f.plan.reduce((s, r) => s + Number(r.interest), 0)
  const first = f.plan[0]
  const last = f.plan[f.plan.length - 1]
  const firstName = f.borrower.name.split(' ')[0]
  const { default: autoTable } = await import('jspdf-autotable')
  const after = () => (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY

  let y = drawLetterhead(doc, who, logo)

  // Title, with the approval stamp on the right
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(19)
  doc.setTextColor(...brand)
  doc.text('LOAN FORM', M, y + 3)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(9.5)
  doc.setTextColor(...MUTED)
  doc.text(`Ref. ${f.loan_no}  ·  Issued ${longDate(f.disbursed_on)}`, M, y + 9)
  doc.setDrawColor(...SAFFRON)
  doc.setLineWidth(0.8)
  doc.roundedRect(W - M - 52, y - 5, 52, 17, 2, 2, 'S')
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(13)
  doc.setTextColor(...brand)
  doc.text('APPROVED', W - M - 26, y + 3, { align: 'center' })
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(7.5)
  doc.setTextColor(...MUTED)
  doc.text(`by the SACCO · ${longDate(f.approved_on ?? f.disbursed_on)}`, W - M - 26, y + 8.5, { align: 'center' })
  y += 20

  // To the member
  doc.setFillColor(...tint(0.93))
  doc.roundedRect(M, y, W - 2 * M, 23, 2, 2, 'F')
  doc.setFontSize(8)
  doc.setTextColor(...MUTED)
  doc.text('TO', M + 5, y + 6)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(12)
  doc.setTextColor(...INK)
  doc.text(f.borrower.name, M + 5, y + 12.5)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(9)
  doc.setTextColor(...MUTED)
  const ids = [f.borrower.account_no && `Account no. ${f.borrower.account_no}`, f.borrower.employee_no && `Employee no. ${f.borrower.employee_no}`].filter(Boolean).join('   ·   ')
  const work = [f.borrower.position, f.borrower.department].filter(Boolean).join(', ')
  doc.text([ids, work].filter(Boolean), M + 5, y + 17.5)
  y += 31

  doc.setFontSize(10)
  doc.setTextColor(...INK)
  doc.text(`Dear ${firstName},`, M, y)
  y += 7
  const para = (text: string, size = 10) => {
    doc.setFontSize(size)
    const lines = doc.splitTextToSize(text, W - 2 * M)
    doc.text(lines, M, y)
    y += lines.length * (size * 0.48) + 3
  }
  para(
    `We are pleased to confirm that your ${f.product_name ?? 'loan'} of ${cur} ${money(amount)} (${amountInWords(amount)} ${cur === 'UGX' ? 'Uganda shillings' : cur} only)` +
      `${f.purpose ? ` for ${f.purpose.replace(/\.$/, '')}` : ''} was approved by the SACCO and paid out to you on ${longDate(f.disbursed_on)}` +
      `${f.disbursement_ref ? ` (${f.disbursement_ref})` : ''}. This form sets out the loan, its terms, and the amount and date of every payment expected from you. Please keep it.`,
  )
  y += 1

  // The loan, two columns of facts
  const facts: [string, string][] = [
    ['Loan number', f.loan_no],
    ['Type of loan', f.product_name ?? 'Loan'],
    ['Amount of the loan', `${cur} ${money(amount)}`],
    ['Interest', `${f.interest_rate_monthly}% a month (reducing)`],
    ['Repayment period', `${f.months} months`],
    ['Monthly instalment', first ? `${cur} ${money(first.total)}` : '—'],
    ['Total interest', `${cur} ${money(interest)}`],
    ['Total to repay', `${cur} ${money(amount + interest)}`],
    ['Processing fee', fee ? `${cur} ${money(fee)}${f.fee_from_savings ? ' (from savings)' : ' (from the payout)'}` : 'None'],
    ...(cleared ? ([['Cleared your earlier loan', `${cur} ${money(cleared)}`]] as [string, string][]) : []),
    ['Amount you received', `${cur} ${money(amount - (f.fee_from_savings ? 0 : fee) - cleared)}`],
    ['First payment due', first ? longDate(first.due_date) : '—'],
    ['Last payment due', last ? longDate(last.due_date) : '—'],
    ['Applied on', longDate(f.applied_on)],
  ]
  const half = Math.ceil(facts.length / 2)
  const rows = Array.from({ length: half }, (_, i) => [...facts[i], ...(facts[i + half] ?? ['', ''])])
  autoTable(doc, {
    startY: y,
    margin: { left: M, right: M },
    head: [[{ content: 'The loan', colSpan: 4 }]],
    body: rows,
    theme: 'plain',
    headStyles: { fillColor: brand, textColor: [255, 255, 255], fontStyle: 'bold', fontSize: 9.5, cellPadding: 2.4 },
    styles: { font: 'helvetica', fontSize: 9, cellPadding: 2, textColor: INK, lineColor: RULE, lineWidth: { bottom: 0.15 } as never },
    columnStyles: { 0: { textColor: MUTED, cellWidth: 38 }, 1: { fontStyle: 'bold', cellWidth: (W - 2 * M) / 2 - 38 }, 2: { textColor: MUTED, cellWidth: 38 }, 3: { fontStyle: 'bold' } },
  })
  y = after() + 6

  if (f.guarantors.length) {
    autoTable(doc, {
      startY: y,
      margin: { left: M, right: M },
      head: [['Guaranteed by', 'Account no.', `Amount guaranteed (${cur})`]],
      body: f.guarantors.map((g) => [g.full_name, g.account_no ?? '', money(g.amount)]),
      theme: 'plain',
      headStyles: { fillColor: tint(0.88), textColor: INK, fontStyle: 'bold', fontSize: 8.5 },
      styles: { font: 'helvetica', fontSize: 9, cellPadding: 2, textColor: INK, lineColor: RULE, lineWidth: { bottom: 0.15 } as never },
      columnStyles: { 2: { halign: 'right' } },
      didParseCell: (d) => {
        if (d.section === 'head' && d.column.index === 2) d.cell.styles.halign = 'right'
      },
    })
    y = after() + 6
  }

  // When each payment is expected
  if (y > H - 70) {
    doc.addPage()
    y = drawLetterhead(doc, who, logo)
  }
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(11)
  doc.setTextColor(...brand)
  doc.text('Repayment plan: when each payment is expected', M, y)
  y += 3
  autoTable(doc, {
    startY: y,
    margin: { left: M, right: M, top: 44, bottom: 22 },
    head: [['No.', 'Due by', `Principal (${cur})`, `Interest (${cur})`, `Instalment (${cur})`, `Balance after (${cur})`]],
    body: f.plan.map((r) => [String(r.number), longDate(r.due_date), money(r.principal), money(r.interest), money(r.total), money(r.balance)]),
    foot: [['', 'Total', money(amount), money(interest), money(amount + interest), '']],
    showFoot: 'lastPage',
    theme: 'plain',
    headStyles: { fillColor: brand, textColor: [255, 255, 255], fontStyle: 'bold', fontSize: 8.5, halign: 'right' },
    footStyles: { fillColor: tint(0.9), textColor: INK, fontStyle: 'bold', fontSize: 9, halign: 'right' },
    styles: { font: 'helvetica', fontSize: 8.8, cellPadding: 1.8, textColor: INK, halign: 'right', lineColor: RULE, lineWidth: { bottom: 0.12 } as never },
    columnStyles: { 0: { halign: 'center', cellWidth: 12 }, 1: { halign: 'left' } },
    alternateRowStyles: { fillColor: [250, 249, 246] },
    didParseCell: (d) => {
      if ((d.section === 'head' || d.section === 'foot') && d.column.index <= 1) d.cell.styles.halign = d.column.index === 0 ? 'center' : 'left'
    },
    didDrawPage: (d) => {
      if (d.pageNumber > 1) drawLetterhead(doc, who, logo)
    },
  })
  y = after() + 6

  // How repayment works, then who approved it and the signatures
  if (y > H - 92) {
    doc.addPage()
    y = drawLetterhead(doc, who, logo)
  }
  doc.setFont('helvetica', 'normal')
  doc.setTextColor(...MUTED)
  para('Instalments are deducted from your salary through the payroll each month. If a month is paid short, its unpaid interest is added to the loan and the months left are adjusted; paying more than the instalment reduces the loan. You may pay the loan off early at any time and pay interest only for the months already started.', 8.8)
  y += 3

  const boxW = (W - 2 * M - 6) / 2
  const box = (x: number, title: string, lines: string[]) => {
    doc.setDrawColor(...RULE)
    doc.setLineWidth(0.3)
    doc.roundedRect(x, y, boxW, 22, 2, 2, 'S')
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(7.5)
    doc.setTextColor(...MUTED)
    doc.text(title.toUpperCase(), x + 4, y + 5.5)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(10)
    doc.setTextColor(...INK)
    doc.text(lines[0], x + 4, y + 12)
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(8.5)
    doc.setTextColor(...MUTED)
    doc.text(lines.slice(1), x + 4, y + 17)
  }
  box(M, 'Approved by', [f.approved_by ?? 'The SACCO office', [f.approved_role, f.approved_on && longDate(f.approved_on)].filter(Boolean).join(' · ')])
  box(M + boxW + 6, 'Paid out by', [f.paid_by ?? 'The SACCO office', [longDate(f.disbursed_on), f.disbursement_ref].filter(Boolean).join(' · ')])
  y += 36

  doc.setDrawColor(...MUTED)
  doc.setLineWidth(0.2)
  const sig = (x: number, label: string) => {
    doc.line(x, y, x + 52, y)
    doc.setFontSize(8.5)
    doc.setTextColor(...MUTED)
    doc.text(doc.splitTextToSize(label, 52), x, y + 4.5)
  }
  const gap = (W - 2 * M - 3 * 52) / 2
  sig(M, 'Chairperson, Credit Committee')
  sig(M + 52 + gap, 'Treasurer / Manager')
  sig(M + 2 * (52 + gap), `Borrower: ${f.borrower.name}`)

  const pages = doc.getNumberOfPages()
  for (let p = 1; p <= pages; p++) {
    doc.setPage(p)
    drawFooter(doc, who, `${who.sacco?.name ?? 'SACCO'} · Loan form ${f.loan_no}`, M, pages > 1 ? `Page ${p} of ${pages}` : '')
  }
  doc.save(`loan-form-${f.loan_no}.pdf`)
}

// --- Sign-in slips ----------------------------------------------------------------------------

export interface SignInSlip { full_name: string; account_no: string | null; department: string | null; login: string | null; temporary_password: string }

/**
 * Sign-in slips to cut out and hand to members who haven't signed in yet: ten to an A4 page, each
 * with where to go (and a QR code to it), what to sign in with, and their temporary password.
 */
export async function downloadSignInSlips(slips: SignInSlip[], url: string, who: Who) {
  const doc = await newDoc()
  const W = doc.internal.pageSize.getWidth()
  const H = doc.internal.pageSize.getHeight()
  const logo = await loadLogo(who)
  const brand = brandRgb(who)
  const QR = (await import('qrcode')).default
  const qr = await QR.toDataURL(url, { width: 240, margin: 0 })
  const site = url.replace(/^https?:\/\//, '')
  const M = 10
  const cols = 2
  const rows = 5
  const w = (W - 2 * M) / cols
  const h = (H - 2 * M) / rows
  const pad = 5

  slips.forEach((s, i) => {
    if (i > 0 && i % (cols * rows) === 0) doc.addPage()
    const k = i % (cols * rows)
    const x = M + (k % cols) * w
    const y = M + Math.floor(k / cols) * h

    // cut lines
    doc.setDrawColor(200, 200, 200)
    doc.setLineWidth(0.2)
    doc.setLineDashPattern([1.5, 1.5], 0)
    doc.rect(x, y, w, h)
    doc.setLineDashPattern([], 0)

    // the SACCO
    doc.setFillColor(...brand)
    doc.rect(x + 0.3, y + 0.3, w - 0.6, 1.6, 'F')
    drawMark(doc, who, logo, x + pad, y + 5, 7)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(9.5)
    doc.setTextColor(...INK)
    doc.text(who.sacco?.name ?? 'SACCO', x + pad + 9, y + 8.2)
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(7)
    doc.setTextColor(...MUTED)
    doc.text('Your sign-in details · keep this slip private', x + pad + 9, y + 11.6)

    // who it is for
    doc.setFont('helvetica', 'bold')
    doc.setTextColor(...INK)
    // the whole name, smaller if it is long
    let size = 11
    doc.setFontSize(size)
    while (size > 7 && doc.getTextWidth(s.full_name) > w - 2 * pad - 30) doc.setFontSize((size -= 0.5))
    doc.text(s.full_name, x + pad, y + 19)
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(7.5)
    doc.setTextColor(...MUTED)
    doc.text([s.account_no && `Account no. ${s.account_no}`, s.department].filter(Boolean).join('  ·  '), x + pad, y + 23)

    // what to type
    const line = (label: string, value: string, yy: number, big = false) => {
      doc.setFont('helvetica', 'normal')
      doc.setFontSize(7)
      doc.setTextColor(...MUTED)
      doc.text(label.toUpperCase(), x + pad, yy)
      doc.setFont(big ? 'courier' : 'helvetica', 'bold')
      doc.setFontSize(big ? 13 : 9.5)
      doc.setTextColor(...(big ? brand : INK))
      doc.text(value, x + pad, yy + (big ? 5.2 : 4.3))
    }
    line('Go to', site, y + 29)
    line('Sign in with', s.login ?? '—', y + 37.5)
    line('Temporary password', s.temporary_password, y + 46, true)

    // the QR code to the site
    doc.addImage(qr, 'PNG', x + w - pad - 24, y + 17, 24, 24)
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(6.2)
    doc.setTextColor(...MUTED)
    doc.text('Scan to open', x + w - pad - 12, y + 44, { align: 'center' })
    doc.text(doc.splitTextToSize('You choose your own password the first time you sign in.', 30), x + w - pad - 12, y + 48, { align: 'center' })
  })
  doc.save(`sign-in-slips-${new Date().toISOString().slice(0, 10)}.pdf`)
}

/**
 * The same sign-in details as one list, A4 by name, for the office's file: each row has where
 * they sign in, their temporary password and a space for them to sign that they received it.
 */
export async function downloadLoginList(slips: SignInSlip[], url: string, who: Who) {
  const doc = await newDoc()
  const W = doc.internal.pageSize.getWidth()
  let y = await letterhead(doc, who)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(13)
  doc.setTextColor(...INK)
  doc.text("Members' sign-in details", 18, y + 2)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(8.5)
  doc.setTextColor(...MUTED)
  const site = url.replace(/^https?:\/\//, '')
  const intro = doc.splitTextToSize(`CONFIDENTIAL. ${slips.length} member${slips.length === 1 ? '' : 's'}. Each signs in at ${site} with the details below and chooses their own password the first time. A temporary password stops working once a newer list or slip is made for that member.`, W - 36)
  doc.text(intro, 18, y + 8)
  y += 10 + intro.length * 4

  const sorted = [...slips].sort((a, b) => a.full_name.localeCompare(b.full_name, undefined, { numeric: true, sensitivity: 'base' }))
  const { default: autoTable } = await import('jspdf-autotable')
  const brand = brandRgb(who)
  autoTable(doc, {
    startY: y,
    margin: { left: 18, right: 18, top: 16, bottom: 20 },
    head: [['#', 'Member', 'Account', 'Sign in with', 'Temporary password', 'Received (sign)']],
    body: sorted.map((s, i) => [String(i + 1), s.full_name + (s.department ? `\n${s.department}` : ''), s.account_no ?? '', s.login ?? '-', s.temporary_password, '']),
    theme: 'grid',
    styles: { font: 'helvetica', fontSize: 8.5, cellPadding: 1.8, textColor: INK, lineColor: [220, 216, 208], lineWidth: 0.15, valign: 'middle' },
    headStyles: { fillColor: brand, textColor: [255, 255, 255], fontStyle: 'bold' },
    columnStyles: {
      0: { cellWidth: 8, halign: 'right', textColor: MUTED },
      2: { cellWidth: 17 },
      3: { cellWidth: 26 },
      4: { cellWidth: 36, font: 'courier', fontStyle: 'bold', fontSize: 10, textColor: brand },
      5: { cellWidth: 30 },
    },
    rowPageBreak: 'avoid',
  })
  const pages = doc.getNumberOfPages()
  for (let p = 1; p <= pages; p++) {
    doc.setPage(p)
    drawFooter(doc, who, "Confidential: members' sign-in details. Keep it locked away.", 18, `Page ${p} of ${pages}`)
  }
  doc.save(`member-sign-in-list-${new Date().toISOString().slice(0, 10)}.pdf`)
}

// --- The share certificate --------------------------------------------------------------------

/** A certificate of the member's shares, on a landscape page with a border */
export async function downloadShareCertificate(m: CardMember, shares: number, sharePrice: number, capital: number, who: Who) {
  const doc = await newDoc('landscape')
  const W = doc.internal.pageSize.getWidth()
  const H = doc.internal.pageSize.getHeight()
  const brand = brandRgb(who)
  const cur = who.sacco?.currency ?? 'UGX'
  const logo = await loadLogo(who)

  // Borders: brand, then a fine saffron line inside
  doc.setDrawColor(...brand)
  doc.setLineWidth(2.2)
  doc.rect(9, 9, W - 18, H - 18)
  doc.setDrawColor(...SAFFRON)
  doc.setLineWidth(0.6)
  doc.rect(13, 13, W - 26, H - 26)

  drawMark(doc, who, logo, W / 2 - 9, 21, 18)
  doc.setTextColor(...INK)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(16)
  doc.text((who.sacco?.name ?? 'SACCO').toUpperCase(), W / 2, 50, { align: 'center' })
  if (who.sacco?.slogan) {
    doc.setFont('helvetica', 'italic')
    doc.setFontSize(9.5)
    doc.setTextColor(...MUTED)
    doc.text(who.sacco.slogan, W / 2, 56, { align: 'center' })
  }
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(28)
  doc.setTextColor(...brand)
  doc.text('SHARE CERTIFICATE', W / 2, 74, { align: 'center' })
  doc.setFillColor(...SAFFRON)
  doc.rect(W / 2 - 25, 78, 50, 1, 'F')

  const year = new Date().getFullYear()
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(9)
  doc.setTextColor(...MUTED)
  doc.text(`Certificate no. SC-${m.account_no ?? 'M'}-${year}`, 22, 30)
  doc.text(`Account no. ${m.account_no ?? '-'}`, W - 22, 30, { align: 'right' })

  doc.setFontSize(12)
  doc.setTextColor(...INK)
  doc.text('This is to certify that', W / 2, 92, { align: 'center' })
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(22)
  doc.text(m.full_name, W / 2, 104, { align: 'center' })
  doc.setDrawColor(...MUTED)
  doc.setLineWidth(0.2)
  doc.line(W / 2 - 70, 107, W / 2 + 70, 107)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(12)
  const text = shares > 0 && sharePrice > 0
    ? `is the registered holder of ${shares.toLocaleString('en-US')} fully paid share${shares === 1 ? '' : 's'} of ${cur} ${money(sharePrice)} each in ${who.sacco?.name ?? 'the SACCO'}, held under its rules and by-laws${capital > shares * sharePrice ? `, with a further ${cur} ${money(capital - shares * sharePrice)} paid towards the next share` : ''}.`
    : `holds a share capital of ${cur} ${money(capital)} in ${who.sacco?.name ?? 'the SACCO'}, held under its rules and by-laws.`
  doc.text(doc.splitTextToSize(text, W - 80), W / 2, 118, { align: 'center' })
  doc.setFontSize(10)
  doc.setTextColor(...MUTED)
  doc.text(`Total share capital ${cur} ${money(capital)} (${amountInWords(capital)} ${cur === 'UGX' ? 'Uganda shillings' : cur} only)`, W / 2, 134, { align: 'center' })

  doc.text(`Given on ${longDate(new Date())}`, W / 2, 148, { align: 'center' })
  doc.setDrawColor(...MUTED)
  doc.line(40, 175, 110, 175)
  doc.line(W - 110, 175, W - 40, 175)
  doc.setFontSize(9)
  doc.text('Chairperson', 75, 181, { align: 'center' })
  doc.text('Secretary', W - 75, 181, { align: 'center' })
  doc.save(`share-certificate-${m.account_no ?? 'member'}.pdf`)
}

// --- The membership form ----------------------------------------------------------------------

export interface FormMember {
  full_name: string
  account_no: string | null
  employee_no: string | null
  joined_on: string | null
  date_of_birth: string | null
  gender: string | null
  national_id: string | null
  phone: string | null
  email: string | null
  department: string | null
  position: string | null
  address: string | null
  photo_url?: string | null
}
export interface FormKin { full_name: string; relationship: string; phone: string | null; share: string }

/**
 * Everything the SACCO holds about a member, on one page in the shape of a membership form:
 * their details, their photo, their next of kin, savings and shares on the day, and a place to
 * sign. Members keep it, or correct it in pen and hand it to the office.
 */
export async function downloadMembershipForm(m: FormMember, kin: FormKin[], money: { savings: string; shares: string } | null, who: Who) {
  const doc = await newDoc()
  const W = doc.internal.pageSize.getWidth()
  const brand = brandRgb(who)
  let y = await letterhead(doc, who)
  const dash = (v: string | null | undefined) => (v && String(v).trim() ? String(v) : '—')

  // Title, and the photo on the right
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(18)
  doc.setTextColor(...INK)
  doc.text('Membership form', 18, y + 4)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(9)
  doc.setTextColor(...MUTED)
  doc.text(`The member's details as ${who.sacco?.name ?? 'the SACCO'} holds them on ${longDate(new Date())}.`, 18, y + 10)
  const photo = await loadPhoto(m.photo_url)
  const px = W - 18 - 30
  doc.setDrawColor(214, 211, 209)
  doc.setLineWidth(0.3)
  doc.roundedRect(px, y - 6, 30, 36, 2, 2, 'S')
  if (photo) {
    doc.addImage(photo, 'JPEG', px + 1, y - 5, 28, 34)
  } else {
    doc.setFontSize(8)
    doc.text('Photo', px + 15, y + 13, { align: 'center' })
  }
  y += 18

  // A titled section: a band in the brand colour with the title in white
  const section = (title: string) => {
    if (y > 250) {
      footer(doc, who, `${who.sacco?.name ?? 'SACCO'} · Membership form · ${m.account_no ?? ''}`)
      doc.addPage()
      y = 20
    }
    doc.setFillColor(...brand)
    doc.roundedRect(18, y, W - 36 - (y < 70 ? 34 : 0), 7, 1.2, 1.2, 'F')
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(9)
    doc.setTextColor(255, 255, 255)
    doc.text(title.toUpperCase(), 21, y + 4.8)
    y += 11
  }
  // Two labelled fields side by side, with a line under each, like a filled-in form
  const pair = (a: [string, string], b?: [string, string]) => {
    const colW = (W - 36 - 8) / 2
    for (const [i, f] of [a, b].entries()) {
      if (!f) continue
      const x = 18 + i * (colW + 8)
      doc.setFont('helvetica', 'normal')
      doc.setFontSize(7.5)
      doc.setTextColor(...MUTED)
      doc.text(f[0].toUpperCase(), x, y)
      doc.setFont('helvetica', 'bold')
      doc.setFontSize(10.5)
      doc.setTextColor(...INK)
      doc.text(doc.splitTextToSize(f[1], colW)[0], x, y + 5.2)
      doc.setDrawColor(231, 227, 218)
      doc.line(x, y + 7.2, x + colW, y + 7.2)
    }
    y += 12.5
  }

  section('1. The member')
  pair(['Full name', dash(m.full_name)])
  pair(['Account number', dash(m.account_no)], ['Employee number', dash(m.employee_no)])
  pair(['Member since', m.joined_on ? longDate(m.joined_on) : '—'], ['Date of birth', m.date_of_birth ? longDate(m.date_of_birth) : '—'])
  pair(['Gender', m.gender ? m.gender[0].toUpperCase() + m.gender.slice(1) : '—'], ['National ID number', dash(m.national_id)])
  pair(['Phone', dash(m.phone)], ['Email', dash(m.email)])
  pair(['Department', dash(m.department)], ['Position', dash(m.position)])
  pair(['Address', dash(m.address)])

  section('2. Next of kin')
  doc.setFontSize(8)
  doc.setFont('helvetica', 'bold')
  doc.setTextColor(...MUTED)
  const cols = [18, 82, 128, W - 18]
  doc.text('NAME', cols[0], y)
  doc.text('RELATIONSHIP', cols[1], y)
  doc.text('PHONE', cols[2], y)
  doc.text('SHARE', cols[3], y, { align: 'right' })
  y += 2.5
  const rows = kin.length ? kin : [null, null]
  for (const k of rows) {
    doc.setDrawColor(231, 227, 218)
    doc.line(18, y + 6, W - 18, y + 6)
    if (k) {
      doc.setFont('helvetica', 'normal')
      doc.setFontSize(10)
      doc.setTextColor(...INK)
      doc.text(doc.splitTextToSize(k.full_name, 60)[0], cols[0], y + 4.5)
      doc.text(k.relationship, cols[1], y + 4.5)
      doc.text(k.phone ?? '—', cols[2], y + 4.5)
      doc.text(`${Number(k.share)}%`, cols[3], y + 4.5, { align: 'right' })
    }
    y += 8
  }
  if (!kin.length) {
    doc.setFont('helvetica', 'italic')
    doc.setFontSize(8)
    doc.setTextColor(...MUTED)
    doc.text('None recorded yet: write them in and hand the form to the SACCO office.', 18, y + 1)
    y += 4
  }
  y += 6

  if (money) {
    section(`3. Savings and shares on ${longDate(new Date())}`)
    const fmt = (v: string) => `UGX ${Math.round(Number(v)).toLocaleString('en-GB')}`
    pair(['Savings', fmt(money.savings)], ['Share capital', fmt(money.shares)])
  }

  section(`${money ? 4 : 3}. Declaration`)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(9)
  doc.setTextColor(...INK)
  const text = 'I confirm that the details above are correct. Where something is wrong or missing, I have written the correction on this form.'
  doc.text(doc.splitTextToSize(text, W - 36), 18, y)
  y += 22
  doc.setDrawColor(120, 113, 108)
  const half = (W - 36 - 12) / 2
  doc.line(18, y, 18 + half, y)
  doc.line(18 + half + 12, y, W - 18, y)
  doc.setFontSize(8)
  doc.setTextColor(...MUTED)
  doc.text("Member's signature and date", 18, y + 4.5)
  doc.text('For the SACCO (name, signature, stamp)', 18 + half + 12, y + 4.5)

  footer(doc, who, `${who.sacco?.name ?? 'SACCO'} · Membership form · ${m.account_no ?? ''}`)
  doc.save(`membership-form-${m.account_no ?? 'member'}.pdf`)
}

// --- The loan guarantee form --------------------------------------------------------------------

/** GET /loans/{id}/guarantee-form; missing parts print as blanks to fill in by hand */
export interface GuaranteeFormData {
  borrower: { full_name: string; account_no: string | null; employee_no: string | null; phone: string | null; department: string | null } | null
  loan: {
    loan_no: string
    product_name: string | null
    amount: string
    months: number
    interest_rate_monthly: string
    purpose: string | null
    applied_on: string
    monthly: string
    self_cover: string
    cover_needed: string
    cover_agreed: string
    cover_left: string
  } | null
  guarantor: { full_name: string; account_no: string | null; employee_no: string | null; phone: string | null; department: string | null; amount: string } | null
}

/**
 * The printed form for a member who guarantees a colleague's loan on paper (they can't, or would
 * rather not, use the system). Filled in from the loan when there is one; blank otherwise. The
 * office records the signed form on the loan ("Signed on paper").
 */
export async function downloadGuaranteeForm(f: GuaranteeFormData, who: Who) {
  const doc = await newDoc()
  const W = doc.internal.pageSize.getWidth()
  const M = 18
  const brand = brandRgb(who)
  const tint = brand.map((v) => Math.round(v + (255 - v) * 0.92)) as RGB
  const sacco = who.sacco?.name ?? 'the SACCO'
  const ugx = (v: string) => `UGX ${money(v)}`
  const b = f.borrower
  const l = f.loan
  const g = f.guarantor
  let y = await letterhead(doc, who)

  // Title, and the loan's reference on the right
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(19)
  doc.setTextColor(...INK)
  doc.text('Loan guarantee form', M, y + 3)
  doc.setFillColor(...SAFFRON)
  doc.rect(M, y + 6, 26, 1.1, 'F')
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(8.5)
  doc.setTextColor(...MUTED)
  doc.text(doc.splitTextToSize(`For a member of ${sacco} who guarantees a colleague's loan on paper. Fill it in, sign it, and hand it to the SACCO office.`, 112), M, y + 12)
  const refW = 46
  doc.setFillColor(...tint)
  doc.roundedRect(W - M - refW, y - 5, refW, 19, 2, 2, 'F')
  doc.setFontSize(7)
  doc.text('LOAN NUMBER', W - M - refW + 4, y + 0.5)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(13)
  doc.setTextColor(...brand)
  if (l) doc.text(l.loan_no, W - M - refW + 4, y + 7)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(7.5)
  doc.setTextColor(...MUTED)
  doc.text(l ? `Applied ${longDate(l.applied_on)}` : 'Written in by the office', W - M - refW + 4, y + 11.5)
  y += 20

  // Pieces: a section band, and labelled fields with a line to write on, one to three to a row
  const section = (title: string) => {
    doc.setFillColor(...brand)
    doc.roundedRect(M, y, W - 2 * M, 7, 1.2, 1.2, 'F')
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(9)
    doc.setTextColor(255, 255, 255)
    doc.text(title.toUpperCase(), M + 3, y + 4.8)
    y += 10.5
  }
  const fields = (list: [string, string | null | undefined][]) => {
    const gap = 8
    const colW = (W - 2 * M - gap * (list.length - 1)) / list.length
    list.forEach(([label, value], i) => {
      const x = M + i * (colW + gap)
      doc.setFont('helvetica', 'normal')
      doc.setFontSize(7)
      doc.setTextColor(...MUTED)
      doc.text(label.toUpperCase(), x, y)
      if (value && String(value).trim()) {
        doc.setFont('helvetica', 'bold')
        doc.setFontSize(10.5)
        doc.setTextColor(...INK)
        doc.text(doc.splitTextToSize(String(value), colW)[0], x, y + 5.3)
      }
      doc.setDrawColor(...LINE)
      doc.setLineWidth(0.25)
      doc.line(x, y + 7.3, x + colW, y + 7.3)
    })
    y += 11.5
  }

  // 1. The borrower
  section('1. The borrower')
  fields([['Full name', b?.full_name], ['Account no.', b?.account_no], ['Employee no.', b?.employee_no], ['Phone', b?.phone]])

  // 2. The loan: its figures in a tinted panel, then how much guarantors must cover
  section('2. The loan')
  const tiles: [string, string][] = [
    ['Amount', l ? ugx(l.amount) : ''],
    ['Period', l ? `${l.months} months` : ''],
    ['Monthly payment', l ? ugx(l.monthly) : ''],
    ['Interest', l ? `${l.interest_rate_monthly}% a month` : ''],
  ]
  const tileW = (W - 2 * M) / 4
  doc.setFillColor(...tint)
  doc.roundedRect(M, y - 2, W - 2 * M, 17, 2, 2, 'F')
  tiles.forEach(([label, value], i) => {
    const x = M + 4 + i * tileW
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(7)
    doc.setTextColor(...MUTED)
    doc.text(label.toUpperCase(), x, y + 3)
    if (value) {
      doc.setFont('helvetica', 'bold')
      doc.setFontSize(12)
      doc.setTextColor(...INK)
      doc.text(value, x, y + 10)
    } else {
      doc.setDrawColor(...LINE)
      doc.line(x, y + 11, x + tileW - 10, y + 11)
    }
  })
  y += 20
  fields([['Purpose', l?.purpose], ['Loan type', l ? `${l.product_name ?? 'Loan'}, reducing balance` : '']])
  if (l) {
    // How the cover adds up, as the SACCO's rules work it out
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(8.5)
    doc.setTextColor(...INK)
    const parts = [
      `The borrower's own savings stand behind ${ugx(l.self_cover)} of it`,
      `guarantors cover ${ugx(l.cover_needed)}`,
      Number(l.cover_agreed) > 0 ? `${ugx(l.cover_agreed)} is already guaranteed, so ${ugx(l.cover_left)} is still to cover` : '',
    ].filter(Boolean)
    doc.text(doc.splitTextToSize(parts.join('; ') + '.', W - 2 * M), M, y)
    y += 7.5
  } else {
    fields([["Borrower's own savings behind the loan (UGX)", ''], ['To be covered by guarantors (UGX)', '']])
  }

  // 3. The guarantor
  section('3. The guarantor')
  fields([['Full name', g?.full_name], ['Account no.', g?.account_no], ['Employee no.', g?.employee_no], ['Phone', g?.phone]])
  // The amount they guarantee: written by hand, in figures and in words
  doc.setDrawColor(...brand)
  doc.setLineWidth(0.5)
  doc.roundedRect(M, y - 2, W - 2 * M, 21, 2, 2, 'S')
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(8)
  doc.setTextColor(...brand)
  doc.text('AMOUNT I GUARANTEE', M + 4, y + 3.5)
  if (g) {
    doc.setFont('helvetica', 'normal')
    doc.setTextColor(...MUTED)
    doc.text(`The borrower asked you for ${ugx(g.amount)}`, W - M - 4, y + 3.5, { align: 'right' })
  }
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(13)
  doc.setTextColor(...INK)
  doc.text('UGX', M + 4, y + 12)
  doc.setDrawColor(...LINE)
  doc.setLineWidth(0.25)
  doc.line(M + 17, y + 12.5, M + 70, y + 12.5)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(7.5)
  doc.setTextColor(...MUTED)
  doc.text('In words', M + 78, y + 12)
  doc.line(M + 92, y + 12.5, W - M - 4, y + 12.5)
  doc.text('Uganda shillings only', W - M - 4, y + 16.5, { align: 'right' })
  y += 24

  // 4. What it means: the SACCO's rules, in plain words
  section('4. What guaranteeing means')
  const points = [
    "Nothing is taken from your savings now. The amount you guarantee is held: you can't withdraw it or pledge it for someone else while the loan is being repaid.",
    'As the loan is repaid the hold gets smaller, and when it is fully repaid you are cleared.',
    'You can guarantee only from savings that are free (not already held for a loan or a withdrawal). The office checks this when it records your form.',
    `If the borrower does not repay, ${sacco} may recover what is unpaid from the amount you guaranteed, under its rules and by-laws.`,
  ]
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(8.5)
  for (const p of points) {
    const lines = doc.splitTextToSize(p, W - 2 * M - 6)
    doc.setFillColor(...SAFFRON)
    doc.circle(M + 1.2, y - 1, 0.9, 'F')
    doc.setTextColor(...INK)
    doc.text(lines, M + 5, y)
    y += lines.length * 3.8 + 1.2
  }
  y += 0.5

  // 5. Signatures
  section('5. Declaration and signatures')
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(9)
  doc.setTextColor(...INK)
  const of = l ? `loan ${l.loan_no} to ${b?.full_name ?? 'the borrower'}` : 'this loan'
  doc.text(doc.splitTextToSize(`I, the guarantor named above, agree to guarantee the amount written above of ${of}, on the terms above.`, W - 2 * M), M, y)
  y += 16
  const sig = (labels: string[]) => {
    const gap = 10
    const w = (W - 2 * M - gap * (labels.length - 1)) / labels.length
    labels.forEach((label, i) => {
      const x = M + i * (w + gap)
      doc.setDrawColor(...MUTED)
      doc.setLineWidth(0.3)
      doc.line(x, y, x + w, y)
      doc.setFontSize(7.5)
      doc.setTextColor(...MUTED)
      doc.text(label, x, y + 4)
    })
    y += 13
  }
  sig(["Guarantor's signature", 'Date', 'Witness (name and signature)'])

  // For the office
  doc.setFillColor(248, 247, 244)
  doc.setDrawColor(...LINE)
  doc.setLineDashPattern([1.2, 1], 0)
  doc.roundedRect(M, y - 4, W - 2 * M, 16, 2, 2, 'FD')
  doc.setLineDashPattern([], 0)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(7.5)
  doc.setTextColor(...MUTED)
  doc.text('FOR THE SACCO OFFICE', M + 4, y + 0.5)
  doc.setFont('helvetica', 'normal')
  const col = (W - 2 * M - 8) / 3
  ;['Received by', 'Date received', 'Recorded in the system by'].forEach((label, i) => {
    const x = M + 4 + i * col
    doc.line(x, y + 7, x + col - 6, y + 7)
    doc.text(label, x, y + 10.5)
  })

  footer(doc, who, `${who.sacco?.name ?? 'SACCO'} · Loan guarantee form${l ? ` · ${l.loan_no}` : ''}`)
  const tag = g ? `-${(g.account_no ?? g.full_name).replace(/[^a-z0-9]+/gi, '-')}` : ''
  doc.save(`guarantee-form${l ? `-${l.loan_no}` : ''}${tag}.pdf`)
}
