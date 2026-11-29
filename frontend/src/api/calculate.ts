/**
 * Calculation API client.
 *
 * A single HTTPS POST sends the complete assessment once. The request carries no
 * identifier, no cookie and no assessment token; the response is validated with Zod
 * before anything is rendered. No result is written to any storage medium.
 */

import type { CalculationRequest } from '@/domain/answers';
import type { CalculationResponse } from '@/domain/results';
import { calculationRequestSchema, calculationResponseSchema, errorResponseSchema } from '@/validation/schemas';

const DEFAULT_ENDPOINT = '/api/calculate.php';
const REQUEST_TIMEOUT_MS = 60_000;

/** Endpoint location. Override with VITE_API_BASE for a different deployment path. */
export const calculationEndpoint: string = import.meta.env.VITE_API_BASE ?? DEFAULT_ENDPOINT;

export class CalculationError extends Error {
  readonly code: string;

  readonly status: number;

  constructor(code: string, message: string, status = 0) {
    super(message);
    this.name = 'CalculationError';
    this.code = code;
    this.status = status;
  }
}

/**
 * Validates, sends and validates the response of one calculation request.
 */
export interface CalculationProgress {
  readonly progress: number;
  readonly stage?: string;
  readonly message?: string;
  readonly exact: boolean;
}

interface StreamEvent {
  readonly type?: string;
  readonly progress?: number;
  readonly stage?: string;
  readonly message?: string;
  readonly payload?: unknown;
  readonly httpStatus?: number;
  readonly error?: { readonly code?: string; readonly message?: string };
}

async function readCalculationStream(response: Response, onProgress?: (progress: CalculationProgress) => void): Promise<unknown> {
  if (response.body === null) {
    throw new CalculationError('RESPONSE_INVALID', 'The calculation response could not be read.', response.status);
  }
  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';
  let result: unknown = null;
  const streamFailure: { error: { code: string; message: string; status: number } | null } = { error: null };

  const handleLine = (line: string): void => {
    if (line.trim() === '') {
      return;
    }
    let event: StreamEvent;
    try {
      event = JSON.parse(line) as StreamEvent;
    } catch {
      return;
    }
    if (event.type === 'progress' || event.type === 'start') {
      const progress = typeof event.progress === 'number' && Number.isFinite(event.progress) ? event.progress : 0;
      onProgress?.({
        progress: Math.max(0, Math.min(100, progress)),
        stage: event.stage,
        message: event.message,
        exact: true,
      });
      return;
    }
    if (event.type === 'result') {
      result = event.payload;
      return;
    }
    if (event.type === 'error') {
      streamFailure.error = {
        code: event.error?.code ?? 'CALCULATION_FAILED',
        message: event.error?.message ?? 'The calculation could not be completed. Please try again.',
        status: event.httpStatus ?? response.status,
      };
    }
  };

  for (;;) {
    const { done, value } = await reader.read();
    buffer += decoder.decode(value, { stream: !done });
    let newline = buffer.indexOf('\n');
    while (newline >= 0) {
      handleLine(buffer.slice(0, newline));
      buffer = buffer.slice(newline + 1);
      newline = buffer.indexOf('\n');
    }
    if (done) {
      break;
    }
  }
  handleLine(buffer);

  if (streamFailure.error !== null) {
    throw new CalculationError(streamFailure.error.code, streamFailure.error.message, streamFailure.error.status);
  }
  return result;
}

export async function requestCalculation(
  request: CalculationRequest,
  onProgress?: (progress: CalculationProgress) => void,
): Promise<CalculationResponse> {
  // Defence in depth: the same shape is validated again in PHP.
  const payload = calculationRequestSchema.parse(request);

  const controller = new AbortController();
  const timeout = globalThis.setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);

  let response: Response;
  try {
    const separator = calculationEndpoint.includes('?') ? '&' : '?';
    response = await fetch(`${calculationEndpoint}${separator}stream=1`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/x-ndjson',
        'X-QuickRisk-Request': '1',
      },
      body: JSON.stringify(payload),
      cache: 'no-store',
      credentials: 'omit',
      redirect: 'error',
      referrerPolicy: 'no-referrer',
      signal: controller.signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      throw new CalculationError(
        'REQUEST_TIMEOUT',
        'The calculation took too long to complete. Please try again.',
        408,
      );
    }
    throw new CalculationError(
      'NETWORK_ERROR',
      'The calculation could not be sent. Please check your connection and try again.',
      0,
    );
  } finally {
    globalThis.clearTimeout(timeout);
  }

  const contentType = response.headers.get('content-type') ?? '';
  const body: unknown = contentType.includes('application/x-ndjson')
    ? await readCalculationStream(response, onProgress)
    : await response.json().catch(() => null);

  if (!response.ok) {
    const parsedError = errorResponseSchema.safeParse(body);
    if (parsedError.success) {
      throw new CalculationError(
        parsedError.data.error.code,
        parsedError.data.error.message,
        response.status,
      );
    }
    throw new CalculationError(
      'CALCULATION_FAILED',
      'The calculation could not be completed. Please try again.',
      response.status,
    );
  }

  const parsed = calculationResponseSchema.safeParse(body);
  if (!parsed.success) {
    throw new CalculationError(
      'RESPONSE_INVALID',
      'The calculation response could not be validated and has not been displayed.',
      response.status,
    );
  }

  return parsed.data;
}

/**
 * Plain-language guidance for a failed calculation, without exposing internals.
 */
export function describeCalculationError(error: unknown): string {
  if (error instanceof CalculationError) {
    switch (error.code) {
      case 'MODEL_UNAVAILABLE':
        return 'The risk model is temporarily unavailable. Please try again shortly.';
      case 'RATE_LIMITED':
        return 'Too many calculations were requested from this browser. Please wait a few minutes and try again.';
      case 'REQUEST_TIMEOUT':
        return 'The calculation did not complete in time. Your answers are still in this page, so you can try again.';
      case 'DISCLAIMER_NOT_ACKNOWLEDGED':
      case 'DISCLAIMER_VERSION_MISMATCH':
        return 'The disclaimer must be acknowledged at its current version. Please review and accept it again.';
      default:
        return error.message;
    }
  }

  return 'The calculation could not be completed. Please try again.';
}
