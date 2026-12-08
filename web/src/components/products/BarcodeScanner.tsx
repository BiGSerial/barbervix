import { Camera, Keyboard, ScanLine } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { Modal } from '../overlay'
import { Button, TextField } from '../ui'

/**
 * Leitura de código de barras / QR code pela câmera (1.10, E17–E18).
 * A imagem é processada no próprio aparelho e nunca sai dele: só o texto lido é devolvido, e quem
 * decide o que ele significa é o servidor. Usa o leitor nativo do navegador quando existe (Chrome no
 * Android) e, nos demais (iPhone), o leitor embutido no app — sem baixar nada de fora.
 */
const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'code_128', 'code_39', 'itf', 'qr_code', 'data_matrix']

type Detected = { rawValue: string }
type Detector = { detect: (source: HTMLVideoElement) => Promise<Detected[]> }

async function createDetector(): Promise<Detector> {
  const native = (globalThis as unknown as { BarcodeDetector?: { new (o: { formats: string[] }): Detector; getSupportedFormats(): Promise<string[]> } }).BarcodeDetector
  if (native) {
    const supported = await native.getSupportedFormats().catch(() => [] as string[])
    const formats = FORMATS.filter((f) => supported.includes(f))
    if (formats.includes('ean_13') && formats.includes('qr_code')) return new native({ formats })
  }
  const [{ BarcodeDetector, prepareZXingModule }, { default: wasmUrl }] = await Promise.all([
    import('barcode-detector/ponyfill'),
    import('zxing-wasm/reader/zxing_reader.wasm?url'),
  ])
  prepareZXingModule({ overrides: { locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? wasmUrl : prefix + path) } })
  return new BarcodeDetector({ formats: FORMATS as never })
}

function cameraError(e: unknown): string {
  const name = e instanceof DOMException ? e.name : ''
  if (!window.isSecureContext) return 'A câmera só funciona em conexão segura (HTTPS). Digite o código abaixo.'
  if (name === 'NotAllowedError') return 'O acesso à câmera foi negado. Libere a câmera para este site nas configurações do navegador, ou digite o código.'
  if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'Nenhuma câmera encontrada neste aparelho. Digite o código abaixo.'
  if (name === 'NotReadableError') return 'A câmera está em uso por outro app. Feche-o e tente de novo.'
  return 'Não foi possível abrir a câmera. Digite o código abaixo.'
}

export function BarcodeScanner({ open, onClose, onDetected, title = 'Ler código' }: {
  open: boolean; onClose: () => void; onDetected: (code: string) => void; title?: string
}) {
  const video = useRef<HTMLVideoElement>(null)
  const [error, setError] = useState<string | null>(null)
  const [starting, setStarting] = useState(true)
  const [typed, setTyped] = useState('')
  const detected = useRef(onDetected)
  useEffect(() => { detected.current = onDetected })

  useEffect(() => {
    if (!open) return
    let stream: MediaStream | null = null
    let timer: number | undefined
    let stopped = false
    const stop = () => {
      stopped = true
      window.clearTimeout(timer)
      stream?.getTracks().forEach((t) => t.stop()) // desliga a câmera (E18)
    }
    ;(async () => {
      try {
        if (!navigator.mediaDevices?.getUserMedia) throw new DOMException('', 'NotSupportedError')
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } }, audio: false })
        if (stopped) return stop()
        const el = video.current!
        el.srcObject = stream
        await el.play()
        const detector = await createDetector()
        setStarting(false)
        const tick = async () => {
          if (stopped) return
          try {
            const found = el.readyState >= 2 ? await detector.detect(el) : []
            const code = found.find((f) => f.rawValue.trim() !== '')?.rawValue.trim()
            if (code) {
              navigator.vibrate?.(60)
              stop()
              detected.current(code)
              return
            }
          } catch { /* quadro ilegível: tenta o próximo */ }
          timer = window.setTimeout(tick, 180)
        }
        void tick()
      } catch (e) {
        if (!stopped) {
          setStarting(false)
          setError(cameraError(e))
        }
        stop()
      }
    })()
    return stop
  }, [open])

  const submitTyped = () => {
    const code = typed.trim()
    if (code) onDetected(code)
  }

  return (
    <Modal open={open} onOpenChange={(o) => !o && onClose()} title={title}
      description="Aponte para o código de barras ou QR code. A imagem fica só neste aparelho.">
      <div className="flex flex-col gap-4">
        {!error && (
          <div className="relative overflow-hidden rounded-2xl bg-black">
            <video ref={video} className="aspect-[4/3] w-full object-cover" muted playsInline aria-label="Imagem da câmera" />
            <div className="pointer-events-none absolute inset-x-8 top-1/2 h-24 -translate-y-1/2 rounded-xl border-2 border-white/80 shadow-[0_0_0_9999px_rgba(0,0,0,0.35)]">
              <ScanLine className="absolute left-1/2 top-1/2 size-8 -translate-x-1/2 -translate-y-1/2 text-white/80" aria-hidden />
            </div>
            {starting && <p className="absolute inset-x-0 bottom-3 flex items-center justify-center gap-2 text-sm text-white"><Camera className="size-4" aria-hidden /> Abrindo a câmera…</p>}
          </div>
        )}
        {error && <p role="alert" className="rounded-xl bg-warn-soft p-3 text-sm text-ink">{error}</p>}
        <form onSubmit={(e) => { e.preventDefault(); submitTyped() }}>
          <div className="flex items-end gap-2">
            <TextField className="flex-1" label="Ou digite o código" autoComplete="off" value={typed} maxLength={64} onChange={(e) => setTyped(e.target.value)} />
            <Button type="submit" variant="secondary" icon={<Keyboard className="size-4" aria-hidden />} disabled={!typed.trim()}>Usar</Button>
          </div>
          <p className="mt-1.5 text-sm text-muted">Leitor USB ou Bluetooth também funciona aqui.</p>
        </form>
      </div>
    </Modal>
  )
}
