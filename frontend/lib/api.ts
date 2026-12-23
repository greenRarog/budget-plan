// Обращение к серверу бюджета. Запросы идут из браузера напрямую, минуя сервер интерфейса.
// В хранилища браузера ничего не записывается: вход держится на cookie, недоступной скриптам.

export const API_URL = (process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8080').replace(/\/$/, '');

export type FieldErrors = Record<string, string[]>;
type Method = 'GET' | 'POST' | 'PUT' | 'DELETE';

export class ApiError extends Error {
  constructor(
    readonly status: number,
    message: string,
    readonly code: string | null = null,
    readonly fields: FieldErrors = {},
    /** Ответ сервера целиком: подробности отказа для листа и дерева конвертов. */
    readonly details: Record<string, unknown> = {},
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

function readCookie(name: string): string | null {
  const prefix = name + '=';
  for (const part of document.cookie.split('; ')) {
    if (part.startsWith(prefix)) {
      return decodeURIComponent(part.slice(prefix.length));
    }
  }
  return null;
}

/** Запрашивает метку защиты от подделки запросов. Сервер кладёт её в cookie. */
async function fetchCsrfCookie(): Promise<void> {
  await fetch(API_URL + '/sanctum/csrf-cookie', {
    credentials: 'include',
    cache: 'no-store',
    headers: { Accept: 'application/json' },
  });
}

async function send(method: Method, path: string, body: unknown): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }
  if (method !== 'GET') {
    if (readCookie('XSRF-TOKEN') === null) {
      await fetchCsrfCookie();
    }
    const token = readCookie('XSRF-TOKEN');
    if (token !== null) {
      headers['X-XSRF-TOKEN'] = token;
    }
  }
  return fetch(API_URL + path, {
    method,
    credentials: 'include',
    cache: 'no-store',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

const MESSAGES: Record<number, string> = {
  401: 'Нужно войти заново.',
  403: 'Сначала подтвердите адрес почты.',
  419: 'Сессия устарела. Обновите страницу и повторите.',
  429: 'Слишком много попыток. Подождите минуту и повторите.',
  503: 'Данные временно недоступны. Попробуйте позже.',
};

function toError(status: number, payload: unknown): ApiError {
  const data = (typeof payload === 'object' && payload !== null ? payload : {}) as Record<string, unknown>;
  const code = typeof data.code === 'string' ? data.code : null;
  const fields = typeof data.errors === 'object' && data.errors !== null ? (data.errors as FieldErrors) : {};
  if (status === 422 && code !== null && typeof data.message === 'string') {
    // Лист или дерево не приняты: подробности разбирает страница.
    return new ApiError(status, data.message, code, {}, data);
  }
  if (status === 422) {
    const first = Object.values(fields)[0]?.[0];
    return new ApiError(status, first ?? 'Проверьте введённые данные.', code, fields);
  }
  if (status === 409 && typeof data.message === 'string') {
    return new ApiError(status, data.message, code);
  }
  if (status === 404) {
    return new ApiError(status, 'Не найдено.', code);
  }
  return new ApiError(status, MESSAGES[status] ?? 'Ошибка сервера. Повторите позже.', code);
}

export async function api<T>(method: Method, path: string, body?: unknown): Promise<T> {
  let response: Response;
  try {
    response = await send(method, path, body);
    if (response.status === 419) {
      // Метка устарела. Сервер запрос не выполнял, поэтому его можно повторить один раз.
      await fetchCsrfCookie();
      response = await send(method, path, body);
    }
  } catch {
    throw new ApiError(0, 'Нет связи с сервером. Проверьте соединение и повторите.');
  }
  let payload: unknown = null;
  try {
    payload = response.status === 204 ? null : await response.json();
  } catch {
    payload = null;
  }
  if (response.ok) {
    return payload as T;
  }
  throw toError(response.status, payload);
}

/** Имя файла из ответа сервера. Принимается только простое имя из латиницы, цифр, точки и дефиса. */
export function fileName(disposition: string | null, fallback: string): string {
  const match = /filename="([A-Za-z0-9][A-Za-z0-9._-]*\.pdf)"/.exec(disposition ?? '');
  return match ? match[1] : fallback;
}

/**
 * Получает PDF с сервера. Файл проходит только через память страницы:
 * в хранилища браузера ничего не записывается.
 */
export async function fetchPdf(path: string, fallback: string): Promise<{ blob: Blob; name: string }> {
  let response: Response;
  try {
    response = await send('GET', path, undefined);
  } catch {
    throw new ApiError(0, 'Нет связи с сервером. Проверьте соединение и повторите.');
  }
  if (!response.ok) {
    let payload: unknown = null;
    try {
      payload = await response.json();
    } catch {
      payload = null;
    }
    throw toError(response.status, payload);
  }
  if (!(response.headers.get('Content-Type') ?? '').startsWith('application/pdf')) {
    throw new ApiError(response.status, 'Сервер прислал не PDF. Повторите позже.');
  }
  return { blob: await response.blob(), name: fileName(response.headers.get('Content-Disposition'), fallback) };
}

/** Отдаёт полученный файл браузеру на сохранение. */
export function saveFile(blob: Blob, name: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  link.hidden = true;
  document.body.append(link);
  link.click();
  link.remove();
  // Ссылка на файл в памяти нужна браузеру лишь на время начала сохранения.
  window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

export type Profile = { email: string; emailVerified: boolean };
export type BudgetSettings = { timezone: string; atmDenominations: number[] };

/** Суммы в копейках: по плану (округлённые до 100 ₽) и точные. */
export type PlaceTotals = { cashPlan: number; cashExact: number; bankPlan: number; bankExact: number };
export type NodeKind = 'group' | 'envelope';
export type EnvelopeType = 'current' | 'future' | 'reserve' | 'savings';
export type TreeNode = {
  id: string;
  kind: NodeKind;
  name: string;
  parentId: string | null;
  type: EnvelopeType | null;
  archived: boolean;
};
export type BudgetNode = TreeNode & {
  depth: number;
  used: boolean;
  totals: PlaceTotals;
  cashReconciledOn: string | null;
  bankReconciledOn: string | null;
};
export type Habit = { plus: number; transfer: number };
export type BudgetSummary = {
  stateVersion: number;
  settings: BudgetSettings;
  today: string;
  tree: BudgetNode[];
  mainEnvelopeId: string | null;
  total: PlaceTotals;
  documents: { count: number; lastDate: string | null };
  habits: Record<string, Habit>;
  sources: string[];
  purposes: string[];
};

export type DocumentType = 'initial' | 'full' | 'quick' | 'revision';
export type Place = 'cash' | 'bank';
export type ReceiptKind = 'income' | 'storage_return';
export type WithdrawalKind = 'storage' | 'target_expense';
export type PlaceStatus = 'confirmed' | 'entered' | 'skipped';
export type NoteCounts = Record<string, number>;

/** Форма листа, как она уходит на сервер: суммы — строки, как их набрал человек. */
export type WireForm = {
  type: DocumentType;
  date: string;
  note: string;
  receipts: Array<{ source: string; amount: string; place: Place; kind: ReceiptKind; alreadyCredited: boolean }>;
  rows: Array<{
    envelopeId: string;
    cash?: { status: PlaceStatus; amount?: string };
    bank?: { status: PlaceStatus; amount?: string };
    plus: string;
    transfer: string;
    withdrawals: Array<{ place: Place; kind: WithdrawalKind; amount: string; purpose: string }>;
    note?: string;
  }>;
  notes: {
    atmDenominations: number[];
    released: Record<string, NoteCounts>;
    receipts: Record<string, NoteCounts>;
  };
};

export type Balance = { plan: number; exact: number; reconciledOn: string | null };
export type ComputedPlace = {
  accounted: Balance;
  status: PlaceStatus;
  startPlan: number;
  startExact: number;
  change: number;
  withdrawnPlan: number;
  withdrawnActual: number;
  endPlan: number;
  endExact: number;
  emptied: boolean;
  drift: number;
  reconciledOn: string | null;
  differencePlan: number;
  differenceExact: number;
};
export type ComputedRow = {
  envelopeId: string;
  type: EnvelopeType;
  isMain: boolean;
  cash: ComputedPlace;
  bank: ComputedPlace;
  plus: number;
  transfer: number;
  transferActual: number;
  withdrawals: Array<{ place: Place; kind: WithdrawalKind; purpose: string; plan: number; actual: number }>;
  note: string;
  sum: number;
};
export type ComputedDocument = {
  type: DocumentType;
  date: string;
  note: string;
  receipts: Array<{ source: string; amount: number; place: Place; kind: ReceiptKind; alreadyCredited: boolean }>;
  rows: ComputedRow[];
  totals: {
    receipts: number;
    income: number;
    storageReturns: number;
    cashReceipts: number;
    bankReceipts: number;
    distributed: number;
    withdrawnStoragePlan: number;
    withdrawnStorageActual: number;
    withdrawnTargetPlan: number;
    withdrawnTargetActual: number;
    reconciliationSaldoPlan: number;
    reconciliationSaldoExact: number;
    initialBalance: number;
    reconciledPlaces: number;
    skippedPlaces: number;
    remaining: number;
    consumption: number;
    consumptionExact: number;
    unaccountedInflow: number;
    unaccountedInflowExact: number;
  };
  actions: {
    atmNet: number;
    goalTransfers: Array<{ envelopeId: string; plan: number; actual: number }>;
    mainLeavePlan: number | null;
    mainLeaveExact: number | null;
    cashRoundingDrift: number;
    mainBalanceVerified: boolean;
    withdrawFromAtm: number;
    depositToAtm: number;
  };
};
export type PlanAction = {
  kind: string;
  plan: number;
  actual: number;
  envelopeId: string | null;
  notes: NoteCounts | null;
  newNotes: NoteCounts | null;
  purpose: string | null;
  withdrawalKind: WithdrawalKind | null;
};
export type ActionPlan = {
  matchesSheet: boolean;
  actions: PlanAction[];
  notes: {
    rows: Array<{ envelopeId: string; takeOut: NoteCounts; putInExisting: NoteCounts; putInNew: NoteCounts }>;
    atmWithdraw: NoteCounts;
    atmWithdrawAmount: number;
    atmDeposit: NoteCounts;
    exchange: { give: NoteCounts | null; receive: NoteCounts } | null;
    issues: Array<{ code: string; envelopeId: string | null; receiptIndex: number | null }>;
  };
};
export type FormError = { path: string; code: string };
export type Violation = { code: string; envelopeId: string | null; place: Place | null; amount: number | null; detail: string | null };
export type Preview = {
  valid: boolean;
  formErrors: FormError[];
  violations: Violation[];
  document: ComputedDocument | null;
  plan: ActionPlan | null;
};
export type HistoryItem = {
  number: number;
  date: string;
  type: DocumentType;
  committedAt: string;
  receipts: number;
  income: number;
  withdrawn: number;
  isLast: boolean;
};
export type StoredDocument = {
  number: number;
  isLast: boolean;
  committedAt: string;
  tree: TreeNode[];
  mainEnvelopeId: string | null;
  form: WireForm;
  document: ComputedDocument;
  plan: ActionPlan;
};
export type CommitResult = { number: number; stateVersion: number; repeated: boolean };

export const DENOMINATIONS = [5000, 2000, 1000, 500, 200, 100] as const;

// --- Отчёты (R10). Суммы в копейках, все числа считает сервер. ---

export type MoneyPair = { plan: number; exact: number };
export type TypeBalance = PlaceTotals & { type: EnvelopeType };
export type TimelinePoint = { number: number; date: string; type: DocumentType; saved: MoneyPair; total: MoneyPair };
export type Dashboard = { today: string; byType: TypeBalance[]; timeline: TimelinePoint[] };

export type PeriodKind = 'month' | 'quarter' | 'year' | 'all';
export type PeriodBalance = { number: number; date: string; saved: MoneyPair; total: MoneyPair; byType: TypeBalance[] };
export type Stretch = {
  from: string;
  to: string;
  plan: number;
  exact: number;
  unaccountedInflow: number;
  unaccountedInflowExact: number;
  /** Сколько мест не сверено в конце отрезка: их расход попадёт в следующий. */
  skippedPlaces: number;
};
export type Digest = {
  period: { kind: PeriodKind; year: number | null; index: number | null; from: string | null; to: string | null };
  today: string;
  /** Даты первого и последнего листа бюджета. Без листов — null. */
  range: { first: string; last: string } | null;
  documents: { number: number; date: string; type: DocumentType }[];
  opening: PeriodBalance | null;
  closing: PeriodBalance | null;
  initialBalance: number;
  income: number;
  storageReturns: number;
  allocated: number;
  sources: { kind: ReceiptKind; source: string; amount: number }[];
  allocatedByEnvelope: { envelopeId: string; name: string | null; path: string[]; type: EnvelopeType | null; amount: number }[];
  withdrawnToStorage: number;
  withdrawnToTarget: number;
  purposes: { kind: WithdrawalKind; purpose: string; plan: number; actual: number }[];
  consumption: {
    /** false — до первой пары сверок: оценить расход не из чего. Это не ноль. */
    known: boolean;
    plan: number;
    exact: number;
    unaccountedInflow: number;
    unaccountedInflowExact: number;
    stretches: Stretch[];
  };
  savedGrowth: number;
  saved: number;
  balanceChange: number;
};
