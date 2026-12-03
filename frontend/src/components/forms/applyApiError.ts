import type { FieldValues, Path, UseFormSetError } from 'react-hook-form';
import { ApiError, errorMessage } from '../../api/client';

/**
 * Puts a server validation error under the matching input (error.details.field).
 * Returns a general message to show above the form, or null when it was attached to a field.
 */
export function applyApiError<T extends FieldValues>(
  error: unknown,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[],
): string | null {
  if (error instanceof ApiError && error.field !== undefined && (fields as readonly string[]).includes(error.field)) {
    setError(error.field as Path<T>, { type: 'server', message: error.message });
    return null;
  }
  return errorMessage(error);
}
