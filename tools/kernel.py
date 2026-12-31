"""Read x86-64 bzImage metadata without booting it."""
import lzma, struct, re

def check(condition, msg):
    if not condition:
        raise ValueError(msg)

def z(buf,offset):
    check(0<=offset<len(buf),'invalid string address')
    return buf[offset:buf.index(b'\0',offset)].decode('ascii')

def sections(elf):
    check(elf[:6]==b'\x7fELF\x02\x01' and struct.unpack_from('<H',elf,18)[0]==62,'not x86-64')
    at=struct.unpack_from('<Q',elf,40)[0]
    size,n,idx=struct.unpack_from('<HHH',elf,58)
    entries=[struct.unpack_from('<IIQQQQIIQQ',elf,at+i*size) for i in range(n)]
    buf=elf[entries[idx][4]:][:entries[idx][5]]
    return {z(buf,r[0]):(r[3],elf[r[4]:r[4]+r[5]]) for r in entries if r[1]!=8}

def vmlinux(bz):
    off,size=struct.unpack_from('<II',bz,0x248)
    at=((bz[497] or 4)+1)*512+off
    check(0<size<=len(bz)-at,'Invalid kernel payload bounds')
    decoder=lzma.LZMADecompressor(format=lzma.FORMAT_ALONE,memlimit=256<<20)
    elf=decoder.decompress(bz[at:at+size],max_length=256<<20)
    check(decoder.eof,'Truncated or oversized kernel')
    return elf

def build_id(sec):
    data=sec['.notes'][1]
    offset=0
    while offset+12<=len(data):
        n,size,kind=struct.unpack_from('<III',data,offset)
        offset+=12
        name=data[offset:offset+n]
        offset+=(n+3)&~3
        if name==b'GNU\0' and kind==3 and size==20 and offset+size<=len(data):
            return data[offset:offset+size].hex()
        offset+=(size+3)&~3
    raise ValueError('Missing GNU kernel build ID')

def identify(image):
    bz=image.read_bytes()
    check(bz[514:518]==b'HdrS','Expected x86 boot header')
    offset=512+struct.unpack_from('<H',bz,0x20e)[0]
    release=z(bz,offset).split()[0]
    check(re.fullmatch(r'6\.18\.\d{1,4}-Unraid',release),'Kernel series requires review')
    elf=vmlinux(bz)
    check(b'Linux version '+release.encode()+b' ' in elf,'Kernel banner differs from boot header')
    return release,build_id(sections(elf))
