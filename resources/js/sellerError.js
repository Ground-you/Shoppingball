// 서버/네트워크 오류를 판매자가 이해할 수 있는 문장으로 바꾼다.
export function firstError(error, fallback = '요청에 실패했습니다.') {
    const response = error?.response;

    if (!response) {
        return error?.code === 'ECONNABORTED'
            ? '서버 응답이 너무 늦습니다. 잠시 후 다시 시도해 주세요.'
            : '서버에 연결하지 못했습니다. 인터넷 연결과 서버(php artisan serve) 실행 상태를 확인해 주세요.';
    }

    const { status, data } = response;
    const errors = data?.errors;
    if (errors) {
        const first = Object.values(errors)[0];
        if (Array.isArray(first) && first[0]) {
            return first[0];
        }
    }

    if (status === 413 || data?.message === 'The POST data is too large.') {
        return '올리려는 파일 용량이 서버 한도를 넘었습니다. 이미지를 줄이거나 장수를 줄여 주세요. (PHP post_max_size / upload_max_filesize 설정 확인)';
    }
    if (status === 419) return '페이지가 오래되어 요청이 거부되었습니다. 새로고침 후 다시 시도해 주세요. (419)';
    if (status === 401) return '로그인이 만료되었습니다. 다시 로그인해 주세요. (401)';
    if (status === 403) return data?.message || '권한이 없습니다. (403)';
    if (status === 404) return data?.message || '대상을 찾을 수 없습니다. (404)';
    if (status >= 500) {
        const detail = data?.message ? ` — ${data.message}` : '';
        return `서버 내부 오류입니다 (${status})${detail}. storage/logs/laravel.log를 확인해 주세요.`;
    }

    return data?.message || `${fallback} (${status})`;
}
