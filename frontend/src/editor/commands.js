// Editor of the texts with a formatting (Tiptap, the one of Nuxt UI): what it knows, what is under
// the cursor, and the commands of its buttons.
import { onBeforeUnmount, onMounted, reactive } from 'vue'
import { Extension } from '@tiptap/core'
import { Image } from '@tiptap/extension-image'
import { TableKit } from '@tiptap/extension-table'
import { closeHistory } from '@tiptap/pm/history'
import { DOMParser as SliceParser, Fragment, Slice } from '@tiptap/pm/model'
import { StarterKit } from '@tiptap/starter-kit'
import { Editor } from '@tiptap/vue-3'
import { ALIGNED, fromEditor, toEditor } from './content.js'

const MARKS = ['bold', 'italic', 'underline', 'strike', 'code']
const ALIGNABLE = ['paragraph', 'heading']
// Titles the menu does not offer
const NEAREST = { 1: 2, 5: 4, 6: 4 }

// Written as an attribute: the style does not survive the server
const Alignment = Extension.create({
  name: 'alignment',
  addGlobalAttributes: () => [{
    types: ALIGNABLE,
    attributes: {
      align: {
        default: null,
        parseHTML: element => [element.style.textAlign, element.getAttribute('align')].find(value => ALIGNED.includes(value)) ?? null,
        renderHTML: ({ align }) => align === null ? {} : { align }
      }
    }
  }]
})

const EXTENSIONS = [
  // No line added at the end: it would be saved
  StarterKit.configure({ trailingNode: false, link: { openOnClick: false, autolink: false, HTMLAttributes: { target: null, rel: null } } }),
  Image.configure({ inline: true, allowBase64: true }),
  TableKit,
  Alignment
]

/**
 * @param {object} box Ref on the element that holds the editor
 * @param {object} options
 * @param {function(): DocumentFragment} options.content Safe content at the opening
 * @param {function(DocumentFragment): string} options.toHtml Safe HTML to save
 * @param {function(File): Promise<string>} options.imageAddress Address of an image to insert
 * @param {function(File): void} options.imageFailed
 * @param {function(): void} options.changed Called when the user changes the text
 * @param {object} options.attributes Attributes of the editable element
 * @param {object} options.events ProseMirror props: what is done with a paste or a drop
 * @returns {object} State under the cursor, and commands
 */
export function useCommands (box, { content, toHtml, imageAddress, imageFailed, changed, attributes, events }) {
  const at = reactive({ block: 'p', marks: [], list: '', quote: false, align: 'left', table: false, undo: false, redo: false })
  let editor = null

  const follow = () => {
    const level = editor.getAttributes('heading').level
    const block = ALIGNABLE.find(name => editor.isActive(name))
    const can = editor.can()
    Object.assign(at, {
      block: level ? 'h' + (NEAREST[level] ?? level) : editor.isActive('codeBlock') ? 'pre' : 'p',
      marks: MARKS.filter(mark => editor.isActive(mark)),
      list: ['bulletList', 'orderedList'].find(name => editor.isActive(name)) ?? '',
      quote: editor.isActive('blockquote'),
      align: (block && editor.getAttributes(block).align) || 'left',
      table: editor.isActive('table'),
      undo: can.undo(),
      redo: can.redo()
    })
  }
  onMounted(() => {
    editor = new Editor({
      element: box.value,
      extensions: EXTENSIONS,
      content: toEditor(content()),
      editorProps: { attributes, ...events },
      onUpdate: () => changed(),
      onTransaction: () => editor && follow()
    })
    follow()
  })
  onBeforeUnmount(() => editor.destroy())

  const chain = () => editor.chain().focus()
  const replaceAll = fragment => editor.commands.setContent(toEditor(fragment), { emitUpdate: false })
  /** @returns {string} HTML to save */
  const read = () => {
    const parsed = new DOMParser().parseFromString(editor.getHTML(), 'text/html')
    const fragment = parsed.createDocumentFragment()
    fragment.append(...parsed.body.childNodes)
    fromEditor(fragment)
    return toHtml(fragment)
  }

  // A step of its own in the history: undoing it leaves what was typed just before
  const insertSlice = slice => {
    editor.view.dispatch(closeHistory(editor.state.tr))
    editor.view.dispatch(editor.state.tr.replaceSelection(slice).scrollIntoView())
  }
  /** @param {DocumentFragment} fragment Safe content */
  const insert = fragment => {
    const holder = document.createElement('div')
    holder.append(fragment)
    const inside = new DOMParser().parseFromString(toEditor(holder), 'text/html').body
    insertSlice(SliceParser.fromSchema(editor.schema).parseSlice(inside))
  }
  /** @param {string} text Each line becomes a paragraph, except in a block of code */
  const insertText = text => {
    const lines = text.replace(/\r\n?/g, '\n').split('\n')
    if (lines.length === 1 || editor.isActive('codeBlock')) {
      editor.view.dispatch(closeHistory(editor.state.tr))
      editor.view.dispatch(editor.state.tr.insertText(lines.join('\n')).scrollIntoView())
      return
    }
    const { schema } = editor
    insertSlice(new Slice(Fragment.from(lines.map(line => schema.nodes.paragraph.create(null, line === '' ? null : schema.text(line)))), 1, 1))
  }

  const setLink = (address, typed) => {
    if (editor.state.selection.empty && !editor.isActive('link')) {
      chain().insertContent([{ type: 'text', text: typed, marks: [{ type: 'link', attrs: { href: address } }] }]).run()
    } else {
      chain().extendMarkRange('link').setLink({ href: address }).run()
    }
  }

  const isImage = file => /^image\/(?:png|jpeg|gif|webp)$/.test(file.type)
  const insertImages = async files => {
    for (const file of files.filter(isImage)) {
      try {
        const src = await imageAddress(file)
        // Closed while the image was being read
        if (!editor.isDestroyed) chain().insertContent({ type: 'image', attrs: { src, alt: file.name } }).run()
      } catch (error) {
        imageFailed(file)
      }
    }
  }

  const actions = {
    undo: () => chain().undo().run(),
    redo: () => chain().redo().run(),
    bold: () => chain().toggleBold().run(),
    italic: () => chain().toggleItalic().run(),
    underline: () => chain().toggleUnderline().run(),
    strike: () => chain().toggleStrike().run(),
    code: () => chain().toggleCode().run(),
    pre: () => chain().toggleCodeBlock().run(),
    blockquote: () => chain().toggleBlockquote().run(),
    bulletList: () => chain().toggleBulletList().run(),
    orderedList: () => chain().toggleOrderedList().run(),
    rule: () => chain().setHorizontalRule().run(),
    clear: () => chain().unsetAllMarks().run(),
    table: () => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run(),
    addRow: () => chain().addRowAfter().run(),
    addColumn: () => chain().addColumnAfter().run(),
    // The last one takes the table with it
    deleteRow: () => chain().deleteRow().run() || chain().deleteTable().run(),
    deleteColumn: () => chain().deleteColumn().run() || chain().deleteTable().run(),
    style: value => (value === 'p' ? chain().setParagraph() : chain().setHeading({ level: Number(value[1]) })).run(),
    align: value => ALIGNABLE.reduce((all, name) => all.updateAttributes(name, { align: value === 'left' ? null : value }), chain()).run(),
    unlink: () => chain().extendMarkRange('link').unsetLink().run()
  }

  return {
    at,
    read,
    replaceAll,
    insert,
    insertText,
    setLink,
    insertImages,
    isImage,
    run: (name, value) => actions[name](value),
    linkUnderCursor: () => editor.isActive('link') ? String(editor.getAttributes('link').href ?? '') : null,
    setAttributes: attributes => editor?.setOptions({ editorProps: { attributes, ...events } })
  }
}
