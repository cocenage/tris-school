import { focusResponseError } from './errors.js';

export function mediaUploadId(){
    if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    const bytes=crypto.getRandomValues(new Uint8Array(16));
    bytes[6]=(bytes[6]&15)|64; bytes[8]=(bytes[8]&63)|128;
    const hex=Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
    return [hex.slice(0,8),hex.slice(8,12),hex.slice(12,16),hex.slice(16,20),hex.slice(20)].join('-');
}

export async function mediaJson(url, options = {}){
    const target=new URL(url,location.href);
    if(target.origin!==location.origin)throw new Error('Недопустимый адрес загрузки.');
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),45000);
    try {
        const response=await fetch(target.href,{
            ...options, credentials:'same-origin', cache:'no-store', redirect:'error', signal:controller.signal,
            headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||'', ...options.headers},
        });
        const data=await response.json().catch(()=>({}));
        if(!response.ok)throw focusResponseError(response.status,data,'Не удалось выполнить действие с вложением.');
        return data;
    }finally{clearTimeout(timeout);}
}

export async function uploadChunkedMedia(base, file, onProgress=()=>{}){
    if(!file.size||file.size>32*1024*1024)throw new Error('Размер файла должен быть от 1 байта до 32 МБ.');
    const id=mediaUploadId(), size=512*1024;
    let data;
    for(let offset=0,index=0;offset<file.size;offset+=size,index++){
        const end=Math.min(offset+size,file.size);
        data=await mediaJson(base+'/chunks/'+id+'/'+index,{
            method:'PUT', headers:{'Content-Type':'application/octet-stream',
                'X-Upload-Size':String(file.size),'X-Upload-Name':encodeURIComponent(file.name)},
            body:file.slice(offset,end),
        });
        onProgress(Math.round(end/file.size*100));
    }
    if(!data?.complete)throw new Error('Сервер не подтвердил загрузку.');
    return data;
}
