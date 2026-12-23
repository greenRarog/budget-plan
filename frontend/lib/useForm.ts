'use client';

import { useCallback, useRef, useState } from 'react';
import { ApiError, type FieldErrors } from './api';

type State = { busy: boolean; error: string | null; fields: FieldErrors };

/** Отправка формы: защита от двойного нажатия, общая ошибка и ошибки полей. */
export function useForm() {
  const [state, setState] = useState<State>({ busy: false, error: null, fields: {} });
  // Признак «уже отправляется» проверяется сразу, не дожидаясь перерисовки: второе нажатие не уходит на сервер.
  const running = useRef(false);

  const submit = useCallback(async <T,>(action: () => Promise<T>): Promise<T | undefined> => {
    if (running.current) {
      return undefined;
    }
    running.current = true;
    setState({ busy: true, error: null, fields: {} });
    try {
      const result = await action();
      setState({ busy: false, error: null, fields: {} });
      return result;
    } catch (error) {
      if (error instanceof ApiError) {
        // Ошибки полей показываются у полей, остальное — общим сообщением.
        const hasFields = Object.keys(error.fields).length > 0;
        setState({ busy: false, error: hasFields ? null : error.message, fields: error.fields });
      } else {
        setState({ busy: false, error: 'Не удалось выполнить действие. Повторите.', fields: {} });
      }
      return undefined;
    } finally {
      running.current = false;
    }
  }, []);

  const fieldError = (name: string): string | undefined => state.fields[name]?.[0];

  return { busy: state.busy, error: state.error, fieldError, submit };
}
